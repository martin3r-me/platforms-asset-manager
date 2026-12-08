<?php

namespace Platform\AssetManager\Tools\Billing;

use Platform\AssetManager\Services\BillingOverviewService;
use Platform\AssetManager\Services\ControllingContext;
use Platform\AssetManager\Services\TenantContext;
use Platform\AssetManager\Tools\Concerns\ResolvesTeam;
use Platform\AssetManager\Tools\Concerns\ResolvesTenant;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;

/**
 * Gestellte Weiterberechnungs-Rechnungen, LLM-lesbar (#1107) — dieselbe Übersicht wie der Bereich
 * „Gestellte Rechnungen“ der Seite Weiterberechnung ({@see BillingOverviewService::overview()}).
 *
 * Beantwortet „welche Monate sind für Broich schon gestellt, welche fehlen, was ist offen?“ im Chat.
 * Read-only und ohne easybill-Aufruf: es liest den zuletzt per Knopf abgeglichenen Stand (`checked_at`).
 */
class BillingRunsTool implements ToolContract, ToolMetadataContract
{
    use ResolvesTeam;
    use ResolvesTenant;

    /** Obergrenze für die Zeilenliste in der Antwort. */
    private const MAX_ROWS = 300;

    public function getName(): string
    {
        return 'asset-manager.billing.runs.GET';
    }

    public function getDescription(): string
    {
        return 'GET /asset-manager/billing/runs - Übersicht der gestellten Weiterberechnungs-Rechnungen (User-Pauschale) '
            . 'je Abrechnungsprofil × Monat: Rechnungsläufe des Moduls plus von Hand in easybill gestellte Rechnungen '
            . '(source=external), mit Menge, Netto (Cent/Euro), Zustand (state: paid|partially_paid|sent|final|draft|'
            . 'created|pending|failed|discarded|cancelled|deleted), easybill-Rechnungsnummer, Belegdatum, Fälligkeit, '
            . 'Zahlung und Link. Dazu je Profil eine Abdeckung der letzten 12 Monate (coverage) mit fehlenden Monaten '
            . '(missing_periods) und doppelt gestellten Monaten. Filter: period (YYYY-MM), profile_id, status '
            . '(ein state oder "billed" für alle gültigen). Read-only; liest den zuletzt abgeglichenen easybill-Stand '
            . '(checked_at) und fragt easybill selbst nicht an — Abgleich per Knopf auf der Seite.';
    }

    public function getSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => array_merge([
                'period'     => ['type' => 'string', 'description' => 'Optional: nur dieser Abrechnungsmonat (YYYY-MM).'],
                'profile_id' => ['type' => 'integer', 'description' => 'Optional: nur dieses Abrechnungsprofil.'],
                'status'     => [
                    'type'        => 'string',
                    'description' => 'Optional: Zustand filtern — "billed" (alle gültigen) oder einer von '
                        . implode(', ', array_keys(BillingOverviewService::STATES)) . '.',
                ],
            ], $this->tenantSchemaProperty()),
            'required' => [],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $teamId = $this->teamId($context);
            if (! $teamId) {
                return ToolResult::error('MISSING_TEAM', 'Kein aktives Team im Kontext. Nutze core__context__GET / core__team__switch.');
            }

            [$tenantId, $tenantError] = $this->resolveTenant($arguments, $context, $teamId);
            if ($tenantError) {
                return $tenantError;
            }
            TenantContext::forceTenant($tenantId);

            // Weiterberechnung gehört zur Controlling-Schicht (ADR 0008).
            if (! app(ControllingContext::class)->enabledFor($teamId)) {
                return ToolResult::error('CONTROLLING_DISABLED', 'Die Controlling-/Kosten-Schicht ist für diesen Tenant deaktiviert (Modul-Einstellungen).');
            }

            $period = trim((string) ($arguments['period'] ?? ''));
            if ($period !== '' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
                return ToolResult::error('VALIDATION_ERROR', 'period muss das Format YYYY-MM haben.');
            }

            $status = trim((string) ($arguments['status'] ?? ''));
            if ($status !== '' && $status !== 'billed' && ! isset(BillingOverviewService::STATES[$status])) {
                return ToolResult::error('VALIDATION_ERROR', 'Unbekannter status "' . $status . '". Erlaubt: billed, '
                    . implode(', ', array_keys(BillingOverviewService::STATES)) . '.');
            }

            $overview = app(BillingOverviewService::class)->overview($teamId, [
                'profile_id' => ! empty($arguments['profile_id']) ? (int) $arguments['profile_id'] : null,
                'period'     => $period,
                'status'     => $status,
            ]);

            if (! empty($arguments['profile_id']) && $overview['profiles'] === []) {
                return ToolResult::error('NOT_FOUND', 'Abrechnungsprofil nicht gefunden.');
            }

            $date = fn ($value) => $value?->format('Y-m-d');

            $rows = array_map(fn (array $r) => [
                'period'               => $r['period'],
                'period_label'         => $r['period_label'],
                'profile_id'           => $r['profile_id'],
                'profile'              => $r['profile'],
                'customer'             => $r['customer'],
                'source'               => $r['source'],
                'run_id'               => $r['run_id'],
                'run_status'           => $r['run_status'],
                'state'                => $r['state'],
                'state_label'          => $r['state_label'],
                'quantity'             => $r['quantity'],
                'total_net_cents'      => $r['total_net_cents'],
                'total_net_eur'        => round($r['total_net_cents'] / 100, 2),
                'easybill_document_id' => $r['easybill_document_id'],
                'number'               => $r['number'],
                'is_sent'              => $r['is_sent'],
                'document_date'        => $date($r['document_date']),
                'due_date'             => $date($r['due_date']),
                'paid_at'              => $date($r['paid_at']),
                'paid_amount_cents'    => $r['paid_amount_cents'],
                'document_url'         => $r['document_url'],
                'statement_attached'   => $r['source'] === 'run' ? $r['attachment_id'] !== null : null,
                'created_at'           => $r['created_at']?->toIso8601String(),
                'checked_at'           => $r['checked_at']?->toIso8601String(),
                'error'                => $r['run_error'],
            ], array_slice($overview['rows'], 0, self::MAX_ROWS));

            $coverage = array_map(fn (array $p) => [
                'profile_id'      => $p['id'],
                'profile'         => $p['name'],
                'customer'        => $p['customer'],
                'active'          => $p['active'],
                'missing_periods' => $p['missing'],
                'double_periods'  => array_keys(array_filter($p['cells'], fn ($c) => $c['double'])),
                'months'          => array_map(fn (array $c) => [
                    'state'  => $c['state'],
                    'label'  => $c['label'],
                    'number' => $c['number'],
                    'double' => $c['double'],
                ], $p['cells']),
            ], $overview['profiles']);

            return ToolResult::success([
                'tenant_id'        => $tenantId,
                'checked_at'       => $overview['checked_at']?->toIso8601String(),
                'checked_hint'     => $overview['checked_at'] === null
                    ? 'Noch nie mit easybill abgeglichen: nur Modul-Läufe, ohne Rechnungsnummer und ohne von Hand gestellte Rechnungen.'
                    : null,
                'coverage'         => $coverage,
                'rows'             => $rows,
                'rows_total'       => $overview['totals']['rows'],
                'rows_truncated'   => $overview['totals']['rows'] > self::MAX_ROWS,
                'billed_net_cents' => $overview['totals']['billed_net_cents'],
                'billed_net_eur'   => round($overview['totals']['billed_net_cents'] / 100, 2),
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler bei der Rechnungsübersicht: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return ['read_only' => true, 'tags' => ['asset-manager', 'billing', 'easybill']];
    }
}
