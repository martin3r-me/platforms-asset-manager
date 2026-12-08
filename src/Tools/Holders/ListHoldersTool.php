<?php

namespace Platform\AssetManager\Tools\Holders;

use Platform\AssetManager\Models\AssetDevice;
use Platform\AssetManager\Models\AssetHolder;
use Platform\AssetManager\Models\AssetItem;
use Platform\AssetManager\Models\AssetUserLicense;
use Platform\AssetManager\Services\TenantContext;
use Platform\AssetManager\Tools\Concerns\ResolvesTeam;
use Platform\AssetManager\Tools\Concerns\ResolvesTenant;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Core\Tools\Concerns\HasStandardGetOperations;

/**
 * Listet Asset-Träger des aktiven Teams (Suche/Filter/Sortierung). Liefert nur Counts je
 * Asset-Träger (Geräte/Lizenzen/Items) — keine Kostensummen (die wären pro Zeile teuer);
 * dafür gibt es asset-manager.employee.GET (360°) bzw. asset-manager.costs.top-employees.GET.
 */
class ListHoldersTool implements ToolContract, ToolMetadataContract
{
    use HasStandardGetOperations;
    use ResolvesTeam;
    use ResolvesTenant;

    public function getName(): string
    {
        return 'asset-manager.holders.GET';
    }

    public function getDescription(): string
    {
        return 'GET /asset-manager/holders - Listet Asset-Träger des aktiven Tenants. Filterbare/'
            . 'durchsuchbare Felder: display_name, user_principal_name, email, department, cost_center, '
            . 'is_active, holder_type, holder_type_pinned, function_system (System eines Funktionskontos), source, billing_excluded_at (op "is_not_null" liefert die von '
            . 'der Weiterberechnung ausgenommenen Träger, "is_null" die übrigen — ADR 0024). Nutze filters (z.B. {"field":"department","op":"eq",'
            . '"value":"IT"}), search, sort, limit/offset. Antwort enthält je Asset-Träger Counts '
            . '(devices/licenses/items) und die zugeordnete Kostenstelle. Für ein Voll-Profil eines '
            . 'einzelnen Asset-Trägers → asset-manager.employee.GET.';
    }

    public function getSchema(): array
    {
        return $this->getStandardGetSchema();
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            $teamId = $this->teamId($context);
            if (!$teamId) {
                return ToolResult::error('MISSING_TEAM', 'Kein aktives Team im Kontext. Nutze core__context__GET / core__team__switch.');
            }

            // Tenant-Grenze (ADR 0016): Default ist die gespeicherte Auswahl des Users. forceTenant()
            // setzt den Kontext fuer den Global Scope, damit JEDE Query unten tenant-rein ist, ohne
            // dass jede einzelne Query angefasst werden muss.
            [$tenantId, $tenantError] = $this->resolveTenant($arguments, $context, $teamId);
            if ($tenantError) {
                return $tenantError;
            }
            TenantContext::forceTenant($tenantId);

            $allowed = ['display_name', 'user_principal_name', 'email', 'department', 'cost_center', 'is_active', 'holder_type', 'holder_type_pinned', 'function_system', 'source', 'billing_excluded_at'];

            $query = AssetHolder::where('team_id', $teamId)->with('costCenter');
            $this->applyStandardFilters($query, $arguments, $allowed);
            $this->applyStandardSearch($query, $arguments, ['display_name', 'user_principal_name', 'email']);
            $this->applyStandardSort($query, $arguments, $allowed, 'display_name', 'asc');

            $result     = $this->applyStandardPaginationResult($query, $arguments);
            $holders  = $result['data'];
            $upns       = $holders->pluck('user_principal_name')->filter()->values()->all();
            $ids        = $holders->pluck('id')->all();

            $deviceCounts  = $upns ? AssetDevice::where('team_id', $teamId)->whereIn('user_principal_name', $upns)
                ->selectRaw('user_principal_name, COUNT(*) AS c')->groupBy('user_principal_name')->pluck('c', 'user_principal_name') : collect();
            $licenseCounts = $upns ? AssetUserLicense::where('team_id', $teamId)->whereIn('user_principal_name', $upns)
                ->selectRaw('user_principal_name, COUNT(*) AS c')->groupBy('user_principal_name')->pluck('c', 'user_principal_name') : collect();
            $itemCounts    = $ids ? AssetItem::where('team_id', $teamId)->whereIn('assignee_id', $ids)
                ->selectRaw('assignee_id, COUNT(*) AS c')->groupBy('assignee_id')->pluck('c', 'assignee_id') : collect();

            $rows = $holders->map(fn (AssetHolder $e) => [
                'id'                  => $e->id,
                'name'                => $e->name,
                'user_principal_name' => $e->user_principal_name,
                'email'               => $e->email,
                'department'          => $e->department,
                'job_title'           => $e->job_title,
                'cost_center'         => $e->cost_center,
                'cost_center_id'      => $e->cost_center_id,
                'cost_center_label'   => $e->costCenter?->label,
                'is_active'           => (bool) $e->is_active,
                // Abrechnungs-Ausnahme (ADR 0024). Getrennt von is_active, weil es etwas anderes
                // aussagt: der Mensch arbeitet, wird aber nicht weiterberechnet.
                'billing_excluded'    => $e->isBillingExcluded(),
                'billing_excluded_reason' => $e->billing_excluded_reason,
                'billing_excluded_at' => $e->billing_excluded_at?->toDateString(),
                'holder_type'         => $e->holder_type,
                'holder_type_label'   => $e->holderTypeLabel(),
                'holder_type_pinned'  => (bool) $e->holder_type_pinned,
                // System eines Funktionskontos — mit der Kostenstelle Pflichtangabe der Kaskade (ADR 0019).
                'function_system'     => $e->function_system,
                'is_person'           => ! $e->isNonPerson(),
                // DEPRECATED (ADR 0017): Alias auf holder_type, damit bestehende Aufrufer nicht brechen.
                'account_type'        => $e->holder_type,
                'source'              => $e->source,
                'counts'              => [
                    'devices'  => (int) ($deviceCounts[$e->user_principal_name] ?? 0),
                    'licenses' => (int) ($licenseCounts[$e->user_principal_name] ?? 0),
                    'items'    => (int) ($itemCounts[$e->id] ?? 0),
                ],
            ])->values()->all();

            return ToolResult::success([
                'holders'  => $rows,
                'pagination' => $result['pagination'],
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Laden der Asset-Träger: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return ['read_only' => true, 'tags' => ['asset-manager', 'holders']];
    }
}
