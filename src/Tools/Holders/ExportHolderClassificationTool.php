<?php

namespace Platform\AssetManager\Tools\Holders;

use Platform\AssetManager\Services\HolderClassificationService;
use Platform\AssetManager\Services\TenantContext;
use Platform\AssetManager\Tools\Concerns\ResolvesTeam;
use Platform\AssetManager\Tools\Concerns\ResolvesTenant;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;

/**
 * Klassifizierung aller Asset-Träger eines Tenants als kompakte Liste — das Gegenstück zu
 * asset-manager.holders.classification.PUT. Gedacht für den Abgleich zwischen Umgebungen
 * (demo → office): die `items` dieser Antwort gehen unverändert in den PUT der Gegenseite.
 */
class ExportHolderClassificationTool implements ToolContract, ToolMetadataContract
{
    use ResolvesTeam;
    use ResolvesTenant;

    public function getName(): string
    {
        return 'asset-manager.holders.classification.GET';
    }

    public function getDescription(): string
    {
        return 'GET /asset-manager/holders/classification - Klassifizierung ALLER Asset-Träger des Tenants '
            . 'als kompakte Liste (ohne Paging): upn, name, holder_type, holder_type_pinned, function_system '
            . '(System eines Funktionskontos), is_active, billing_excluded + billing_exclusion_reason (ADR 0024), '
            . 'cost_center. only_classified=true liefert nur Träger mit einer Entscheidung (Nicht-Person, '
            . 'festgehalten, ausgenommen oder inaktiv). Die items lassen sich unverändert an '
            . 'asset-manager.holders.classification.PUT einer anderen Umgebung/eines anderen Tenants geben '
            . '(Abgleich demo → office). summary zählt Typen, Aktiv-Status und Ausnahmen.';
    }

    public function getSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => array_merge([
                'only_classified' => ['type' => 'boolean', 'description' => 'Nur Träger mit Entscheidung (Default false = alle).'],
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

            $items = app(HolderClassificationService::class)
                ->export($teamId, (int) $tenantId, (bool) ($arguments['only_classified'] ?? false));

            $types = [];
            foreach ($items as $row) {
                $types[$row['holder_type']] = ($types[$row['holder_type']] ?? 0) + 1;
            }
            ksort($types);

            return ToolResult::success([
                'tenant_id' => $tenantId,
                'summary'   => [
                    'total'             => count($items),
                    'by_type'           => $types,
                    'inactive'          => count(array_filter($items, fn ($r) => ! $r['is_active'])),
                    'billing_excluded'  => count(array_filter($items, fn ($r) => $r['billing_excluded'])),
                    'pinned'            => count(array_filter($items, fn ($r) => $r['holder_type_pinned'])),
                    'function_without_system' => count(array_filter($items, fn ($r) => $r['holder_type'] === 'function' && empty($r['function_system']))),
                ],
                'items' => $items,
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Export der Klassifizierung: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category'      => 'query',
            'tags'          => ['asset-manager', 'holders', 'classification', 'export', 'sync'],
            'read_only'     => true,
            'requires_auth' => true,
            'risk_level'    => 'read',
        ];
    }
}
