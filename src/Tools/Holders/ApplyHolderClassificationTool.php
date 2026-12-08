<?php

namespace Platform\AssetManager\Tools\Holders;

use Illuminate\Support\Facades\Gate;
use Platform\AssetManager\Services\HolderClassificationService;
use Platform\AssetManager\Services\TenantContext;
use Platform\AssetManager\Tools\Concerns\ResolvesTeam;
use Platform\AssetManager\Tools\Concerns\ResolvesTenant;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;

/**
 * Klassifizierung vieler Asset-Träger je Zeile abgleichen (Typ, System, Ausnahme, Kostenstelle).
 *
 * Bewusst dünn: die Logik liegt im {@see HolderClassificationService}, der seinerseits die
 * bestehenden Services für Typ und Ausnahme nutzt. `dry_run` ist hier DEFAULT true — ein Abgleich
 * über eine ganze Belegschaft soll man zuerst sehen.
 */
class ApplyHolderClassificationTool implements ToolContract, ToolMetadataContract
{
    use ResolvesTeam;
    use ResolvesTenant;

    public function getName(): string
    {
        return 'asset-manager.holders.classification.PUT';
    }

    public function getDescription(): string
    {
        return 'PUT /asset-manager/holders/classification - Gleicht die Klassifizierung vieler Asset-Träger '
            . 'je Zeile ab, z. B. mit den items aus asset-manager.holders.classification.GET einer anderen '
            . 'Umgebung (demo → office). Schlüssel ist die UPN. Je Zeile zählen nur übergebene Felder: '
            . 'holder_type (person|function|admin|service|external; wird festgehalten, #896 — mit '
            . 'holder_type_pinned=false wird ein gleicher Regel-Typ NICHT zusätzlich festgehalten), '
            . 'function_system (System eines Funktionskontos, nur bei Typ function), billing_excluded + '
            . 'billing_exclusion_reason (Grund Pflicht bei true, ADR 0024), cost_center (Code muss existieren; '
            . '"" leert). is_active wird NICHT übernommen (kommt aus Entra, ADR 0023), Abweichungen stehen '
            . 'in notes. dry_run ist DEFAULT true: Vorschau mit changes je Träger, summary und '
            . 'billing_impact (Mengen/Beträge je Abrechnungsprofil). Erst dry_run=false schreibt — alles in '
            . 'einer Transaktion, Lizenz-Neuverteilung genau einmal. Fehlerhafte Zeilen blockieren den '
            . 'ganzen Lauf; unbekannte UPNs nicht (missing_upns).';
    }

    public function getSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => array_merge([
                'items' => [
                    'type'        => 'array',
                    'description' => 'Zeilen, max. ' . HolderClassificationService::MAX_ITEMS . '.',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'upn'                      => ['type' => 'string', 'description' => 'User Principal Name (Pflicht).'],
                            'holder_type'              => ['type' => 'string', 'enum' => ['person', 'function', 'admin', 'service', 'external']],
                            'holder_type_pinned'       => ['type' => 'boolean', 'description' => 'Wie in der Quelle; Default true.'],
                            'function_system'          => ['type' => 'string', 'description' => 'System des Funktionskontos; "" leert.'],
                            'billing_excluded'         => ['type' => 'boolean'],
                            'billing_exclusion_reason' => ['type' => 'string'],
                            'cost_center'              => ['type' => 'string', 'description' => 'Kostenstellen-Code; "" leert.'],
                            'is_active'                => ['type' => 'boolean', 'description' => 'Nur Vergleich, wird nicht geschrieben.'],
                        ],
                        'required' => ['upn'],
                    ],
                ],
                'dry_run' => ['type' => 'boolean', 'description' => 'Default TRUE (nur Vorschau). false = schreiben.'],
            ], $this->tenantSchemaProperty()),
            'required' => ['items'],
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

            // Schreibrechte (ADR 0004) — auch für die Vorschau: sie zeigt Abrechnungsbeträge.
            if (! Gate::forUser($context->user)->allows('asset-manager.manage', [$teamId])) {
                return ToolResult::error('ACCESS_DENIED', 'Diese Aktion erfordert die Rolle Owner oder Admin im Team.');
            }

            $items = $arguments['items'] ?? null;
            if (is_string($items)) {
                $items = json_decode($items, true);
            }
            if (! is_array($items)) {
                return ToolResult::error('VALIDATION_ERROR', 'items muss eine Liste von Objekten sein.');
            }

            $actorId = isset($context->user->id) ? (int) $context->user->id : null;

            $result = app(HolderClassificationService::class)->apply(
                $teamId,
                (int) $tenantId,
                array_values($items),
                (bool) ($arguments['dry_run'] ?? true),
                $actorId,
            );

            if (! $result['ok'] && ! isset($result['errors'])) {
                return ToolResult::error($result['code'] ?? 'VALIDATION_ERROR', $result['message']);
            }

            // Zeilenfehler als Erfolgs-Payload mit ok=false: der Aufrufer braucht die Liste, nicht nur den Code.
            return ToolResult::success($result + ['tenant_id' => $tenantId]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Abgleich der Klassifizierung: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category'              => 'mutation',
            'tags'                  => ['asset-manager', 'holders', 'classification', 'bulk', 'sync', 'holder-type', 'billing'],
            'read_only'             => false,
            'requires_auth'         => true,
            'risk_level'            => 'write',
            'confirmation_required' => true,
        ];
    }
}
