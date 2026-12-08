<?php

namespace Platform\AssetManager\Services;

use Illuminate\Support\Facades\DB;
use Platform\AssetManager\Models\AssetCostCenter;
use Platform\AssetManager\Models\AssetHolder;
use Platform\AssetManager\Models\AssetHolderEvent;

/**
 * Klassifizierung der Asset-Träger als Ganzes lesen und abgleichen: Typ (samt Festhalten),
 * System eines Funktionskontos, Abrechnungs-Ausnahme mit Grund, Kostenstelle.
 *
 * Gedacht für den Abgleich zwischen zwei Umgebungen oder Tenants (demo → office): `export()`
 * liefert pro Träger eine kompakte Zeile, die `apply()` auf der anderen Seite unverändert als
 * Eingabe nimmt. Schlüssel ist die UPN (ADR 0017), nicht die ID — IDs sind je Datenbank andere.
 *
 * Bewusst KEINE eigene Fachlogik: Typ über {@see HolderTypeService} (Festhalten #896, System
 * nullen, Neuverteilung ADR 0019), Ausnahme über {@see BillingExclusionService} (Grund Pflicht,
 * ADR 0024). Neu ist nur die Bündelung — alle Änderungen in EINER Transaktion und die
 * Lizenz-Neuverteilung genau EINMAL am Ende statt je Typgruppe.
 *
 * `is_active` wird exportiert, aber nicht übernommen: der Status kommt aus Entra (ADR 0023) und
 * würde beim nächsten Verzeichnis-Abgleich überschrieben. Abweichungen werden nur gemeldet.
 */
class HolderClassificationService
{
    /** Höchstzahl Zeilen je Abgleich — eine Tenant-Belegschaft, kein Massenimport. */
    public const MAX_ITEMS = 1000;

    public function __construct(
        protected HolderTypeService $types,
        protected BillingExclusionService $exclusions,
    ) {}

    /**
     * Kompakte Klassifizierungszeile je Träger des Tenants — direkt als `items` für apply() nutzbar.
     *
     * @return list<array<string, mixed>>
     */
    public function export(int $teamId, int $tenantId, bool $onlyClassified = false): array
    {
        $query = AssetHolder::query()
            ->withoutTenantScope()
            ->forTenant($tenantId)
            ->where('team_id', $teamId)
            ->orderBy('user_principal_name');

        if ($onlyClassified) {
            // „Klassifiziert" = alles, was von der Voreinstellung abweicht: Nicht-Person, festgehalten,
            // ausgenommen oder inaktiv. Eine Person mit Regel-Typ ohne Ausnahme trägt keine Entscheidung.
            $query->where(function ($q) {
                $q->where('holder_type', '!=', AssetHolder::TYPE_PERSON)
                    ->orWhere('holder_type_pinned', true)
                    ->orWhereNotNull('billing_excluded_at')
                    ->orWhere('is_active', false);
            });
        }

        return $query->get([
            'id', 'user_principal_name', 'display_name', 'holder_type', 'holder_type_pinned',
            'function_system', 'is_active', 'billing_excluded_at', 'billing_excluded_reason', 'cost_center',
        ])->map(fn (AssetHolder $h) => [
            'upn'                      => $h->user_principal_name,
            'name'                     => $h->display_name,
            'holder_type'              => $h->holder_type,
            'holder_type_pinned'       => (bool) $h->holder_type_pinned,
            'function_system'          => $h->function_system,
            'is_active'                => (bool) $h->is_active,
            'billing_excluded'         => $h->billing_excluded_at !== null,
            'billing_exclusion_reason' => $h->billing_excluded_reason,
            'cost_center'              => $h->cost_center,
        ])->values()->all();
    }

    /**
     * Klassifizierung abgleichen.
     *
     * Je Zeile zählen nur die übergebenen Schlüssel: fehlt `cost_center`, bleibt die Kostenstelle
     * unberührt; `""` leert sie. Unbekannte UPNs blockieren nicht (`missing`), Validierungsfehler
     * dagegen schon — dann wird nichts geschrieben (alles oder nichts, wie #960).
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function apply(int $teamId, int $tenantId, array $items, bool $dryRun = true, ?int $actorId = null): array
    {
        if ($items === []) {
            return $this->fail('VALIDATION_ERROR', 'Keine Zeilen übergeben (items).', $dryRun);
        }

        if (count($items) > self::MAX_ITEMS) {
            return $this->fail('VALIDATION_ERROR', 'Zu viele Zeilen (max. ' . self::MAX_ITEMS . ' je Aufruf).', $dryRun);
        }

        $holders = AssetHolder::query()
            ->withoutTenantScope()
            ->forTenant($tenantId)
            ->where('team_id', $teamId)
            ->get()
            ->keyBy(fn (AssetHolder $h) => $this->key((string) $h->user_principal_name));

        $centers = AssetCostCenter::query()
            ->withoutTenantScope()
            ->forTenant($tenantId)
            ->where('team_id', $teamId)
            ->get(['id', 'code'])
            ->keyBy(fn (AssetCostCenter $c) => (string) $c->code);

        $errors  = [];
        $missing = [];
        $plan    = [];   // holder_id => ['holder' => AssetHolder, 'changes' => [...]]
        $notes   = [];   // reine Hinweise (is_active weicht ab, System an Nicht-Funktionskonto)
        $seen    = [];

        foreach (array_values($items) as $i => $item) {
            $row = $i + 1;

            if (! is_array($item)) {
                $errors[] = ['row' => $row, 'error' => 'Zeile ist kein Objekt.'];
                continue;
            }

            $upn = trim((string) ($item['upn'] ?? $item['user_principal_name'] ?? ''));
            if ($upn === '') {
                $errors[] = ['row' => $row, 'error' => 'upn fehlt.'];
                continue;
            }

            $key = $this->key($upn);
            if (isset($seen[$key])) {
                $errors[] = ['row' => $row, 'upn' => $upn, 'error' => "UPN doppelt (schon in Zeile {$seen[$key]})."];
                continue;
            }
            $seen[$key] = $row;

            /** @var AssetHolder|null $holder */
            $holder = $holders[$key] ?? null;
            if (! $holder) {
                $missing[] = $upn;
                continue;
            }

            $changes = [];
            $rowErrors = [];

            // --- Typ (+ Festhalten) ------------------------------------------------------------
            $targetType = $holder->holder_type;
            if (array_key_exists('holder_type', $item) && $item['holder_type'] !== null && $item['holder_type'] !== '') {
                $type = (string) $item['holder_type'];
                if (! in_array($type, AssetHolder::TYPES, true)) {
                    $rowErrors[] = 'holder_type muss einer von ' . implode('|', AssetHolder::TYPES) . ' sein.';
                } else {
                    $targetType = $type;
                    // Gleicher Typ aus einer Regel wird nur dann festgehalten, wenn die Quelle ihn
                    // festgehalten hatte — sonst bliebe ein Regel-Typ hier für immer eingefroren.
                    $wantsPin = (bool) ($item['holder_type_pinned'] ?? true);
                    if ($type !== $holder->holder_type || ($wantsPin && ! $holder->holder_type_pinned)) {
                        $changes['holder_type'] = [
                            'from' => $holder->holder_type . ($holder->holder_type_pinned ? ' (festgehalten)' : ''),
                            'to'   => $type . ' (festgehalten)',
                        ];
                    }
                }
            }

            // --- System eines Funktionskontos --------------------------------------------------
            if (array_key_exists('function_system', $item)) {
                $system = trim((string) ($item['function_system'] ?? ''));
                $system = $system !== '' ? $system : null;

                if ($system !== null && mb_strlen($system) > 255) {
                    $rowErrors[] = 'function_system ist zu lang (max. 255 Zeichen).';
                } elseif ($targetType === AssetHolder::TYPE_FUNCTION) {
                    if ($system !== $holder->function_system) {
                        $changes['function_system'] = ['from' => $holder->function_system, 'to' => $system];
                    }
                } elseif ($system !== null) {
                    // Spiegelt Holders\Show::save(): ein System gehört nur an ein Funktionskonto.
                    $notes[] = ['upn' => $upn, 'note' => 'function_system ignoriert — Träger ist kein Funktionskonto.'];
                }
            }

            // --- Abrechnungs-Ausnahme ----------------------------------------------------------
            if (array_key_exists('billing_excluded', $item) && $item['billing_excluded'] !== null) {
                $excluded = (bool) $item['billing_excluded'];
                $reason   = trim((string) ($item['billing_exclusion_reason'] ?? ''));

                if ($excluded && $reason === '') {
                    $rowErrors[] = 'billing_exclusion_reason ist Pflicht bei billing_excluded=true (ADR 0024).';
                } elseif (mb_strlen($reason) > BillingExclusionService::REASON_MAX) {
                    $rowErrors[] = 'billing_exclusion_reason ist zu lang (max. ' . BillingExclusionService::REASON_MAX . ' Zeichen).';
                } else {
                    $isExcluded = $holder->isBillingExcluded();
                    $same = $excluded === $isExcluded
                        && (! $excluded || trim((string) $holder->billing_excluded_reason) === $reason);

                    if (! $same) {
                        $changes['billing_excluded'] = [
                            'from'   => $isExcluded ? ('ja: ' . $holder->billing_excluded_reason) : 'nein',
                            'to'     => $excluded ? ('ja: ' . $reason) : 'nein',
                            'value'  => $excluded,
                            'reason' => $excluded ? $reason : null,
                        ];
                    }
                }
            }

            // --- Kostenstelle ------------------------------------------------------------------
            if (array_key_exists('cost_center', $item)) {
                $code = trim((string) ($item['cost_center'] ?? ''));
                if ($code === '') {
                    if ($holder->cost_center !== null || $holder->cost_center_id !== null) {
                        $changes['cost_center'] = ['from' => $holder->cost_center, 'to' => null, 'id' => null];
                    }
                } elseif (! isset($centers[$code])) {
                    $rowErrors[] = "Kostenstelle '{$code}' existiert nicht (asset-manager.cost-centers.POST legt sie an).";
                } elseif ($holder->cost_center !== $code || (int) $holder->cost_center_id !== (int) $centers[$code]->id) {
                    $changes['cost_center'] = ['from' => $holder->cost_center, 'to' => $code, 'id' => (int) $centers[$code]->id];
                }
            }

            // --- Aktiv-Status: nur melden ------------------------------------------------------
            if (array_key_exists('is_active', $item) && $item['is_active'] !== null
                && (bool) $item['is_active'] !== (bool) $holder->is_active) {
                $notes[] = [
                    'upn'  => $upn,
                    'note' => 'is_active weicht ab (hier ' . ($holder->is_active ? 'aktiv' : 'inaktiv')
                        . ', Quelle ' . ((bool) $item['is_active'] ? 'aktiv' : 'inaktiv')
                        . ') — kommt aus Entra und wird nicht übernommen.',
                ];
            }

            if ($rowErrors !== []) {
                $errors[] = ['row' => $row, 'upn' => $upn, 'error' => implode(' ', $rowErrors)];
                continue;
            }

            if ($changes !== []) {
                $plan[$holder->id] = ['holder' => $holder, 'type' => $targetType, 'changes' => $changes];
            }
        }

        $summary = [
            'rows'            => count($items),
            'changed'         => count($plan),
            'unchanged'       => count($items) - count($plan) - count($missing) - count($errors),
            'missing'         => count($missing),
            'errors'          => count($errors),
            'holder_type'     => $this->countChange($plan, 'holder_type'),
            'function_system' => $this->countChange($plan, 'function_system'),
            'billing_excluded' => $this->countChange($plan, 'billing_excluded'),
            'cost_center'     => $this->countChange($plan, 'cost_center'),
        ];

        $changes = array_values(array_map(fn (array $p) => [
            'id'      => $p['holder']->id,
            'upn'     => $p['holder']->user_principal_name,
            'name'    => $p['holder']->display_name,
            'changes' => array_map(fn (array $c) => ['from' => $c['from'], 'to' => $c['to']], $p['changes']),
        ], $plan));

        if ($errors !== []) {
            return [
                'ok'      => false,
                'code'    => 'VALIDATION_ERROR',
                'message' => count($errors) . ' Zeile(n) fehlerhaft — nichts geschrieben. Zeilen korrigieren oder weglassen.',
                'dry_run' => $dryRun,
                'summary' => $summary,
                'errors'  => $errors,
                'missing_upns' => $missing,
                'notes'   => $notes,
                'changes' => $changes,
            ];
        }

        // Wirkung auf die Weiterberechnung — mit der Produktionsregel selbst, je Gruppe (Wert, Grund).
        $exclusionGroups = $this->exclusionGroups($plan);
        $impact = [];
        foreach ($exclusionGroups as $group) {
            $preview = $this->exclusions->setExclusion($teamId, $tenantId, $group['ids'], $group['value'], $group['reason'], $actorId, true);
            if (! empty($preview['impact'])) {
                $impact[] = [
                    'billing_excluded' => $group['value'],
                    'reason'           => $group['reason'],
                    'holders'          => count($group['ids']),
                    'impact'           => $preview['impact'],
                ];
            }
        }

        if ($dryRun || $plan === []) {
            return [
                'ok'      => true,
                'code'    => null,
                'message' => $dryRun
                    ? 'Vorschau: ' . count($plan) . ' Träger würden geändert. Kein Schreibvorgang.'
                    : 'Nichts zu ändern — der Bestand entspricht schon der Vorgabe.',
                'dry_run' => $dryRun,
                'summary' => $summary,
                'billing_impact' => $impact,
                'missing_upns'   => $missing,
                'notes'   => $notes,
                'changes' => $changes,
            ];
        }

        $needsRedistribution = false;

        AssetHolderEvent::actingAs($actorId, function () use ($teamId, $tenantId, $plan, $exclusionGroups, $actorId, &$needsRedistribution) {
            DB::transaction(function () use ($teamId, $tenantId, $plan, $exclusionGroups, $actorId, &$needsRedistribution) {
                // 1. Typ je Zielgruppe — über den Service (Festhalten, System nullen), ohne Neuverteilung.
                $byType = [];
                foreach ($plan as $id => $p) {
                    if (isset($p['changes']['holder_type'])) {
                        $byType[$p['type']][] = $id;
                    }
                }
                foreach ($byType as $type => $ids) {
                    $r = $this->types->setType($teamId, $tenantId, $ids, (string) $type, false, false);
                    if (! $r['ok']) {
                        throw new \RuntimeException('Typ ' . $type . ': ' . $r['message']);
                    }
                    $needsRedistribution = $needsRedistribution || ! empty($r['allocation_touched']);
                }

                // 2. System + Kostenstelle — nach dem Typ, damit ein frisches Funktionskonto sein
                //    System behält (setType nullt es nur beim Wechsel WEG von function).
                foreach ($plan as $id => $p) {
                    $c = $p['changes'];
                    if (! isset($c['function_system']) && ! isset($c['cost_center'])) {
                        continue;
                    }
                    $holder = AssetHolder::query()->withoutTenantScope()->find($id);
                    if (isset($c['function_system'])) {
                        $holder->function_system = $c['function_system']['to'];
                        $needsRedistribution = true;
                    }
                    if (isset($c['cost_center'])) {
                        $holder->cost_center    = $c['cost_center']['to'];
                        $holder->cost_center_id = $c['cost_center']['id'];
                        // Kostenstelle ist die zweite Pflichtangabe eines Funktionskontos (ADR 0019).
                        $needsRedistribution = $needsRedistribution || $p['type'] === AssetHolder::TYPE_FUNCTION;
                    }
                    $holder->save();
                }

                // 3. Abrechnungs-Ausnahme je (Wert, Grund) — über den Service (Grund Pflicht, Urheber).
                foreach ($exclusionGroups as $group) {
                    $r = $this->exclusions->setExclusion($teamId, $tenantId, $group['ids'], $group['value'], $group['reason'], $actorId, false);
                    if (! $r['ok']) {
                        throw new \RuntimeException('Abrechnungs-Ausnahme: ' . $r['message']);
                    }
                }
            });
        });

        // Neuverteilung NACH dem Commit und genau einmal (rechnet eine ganze Periode).
        $redistributed = $needsRedistribution && $this->types->redistribute($teamId, $tenantId);

        return [
            'ok'      => true,
            'code'    => null,
            'message' => count($plan) . ' Träger abgeglichen.' . ($redistributed ? ' Lizenzverteilung neu berechnet.' : ''),
            'dry_run' => false,
            'summary' => $summary,
            'redistributed'  => $redistributed,
            'billing_impact' => $impact,
            'missing_upns'   => $missing,
            'notes'   => $notes,
            'changes' => $changes,
        ];
    }

    protected function key(string $upn): string
    {
        return mb_strtolower(HolderService::normalizeUpn(trim($upn)));
    }

    /** @param array<int, array<string, mixed>> $plan */
    protected function countChange(array $plan, string $field): int
    {
        return count(array_filter($plan, fn (array $p) => isset($p['changes'][$field])));
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan
     * @return list<array{value: bool, reason: string|null, ids: list<int>}>
     */
    protected function exclusionGroups(array $plan): array
    {
        $groups = [];
        foreach ($plan as $id => $p) {
            if (! isset($p['changes']['billing_excluded'])) {
                continue;
            }
            $c   = $p['changes']['billing_excluded'];
            $key = ($c['value'] ? '1' : '0') . '|' . (string) $c['reason'];
            $groups[$key] ??= ['value' => (bool) $c['value'], 'reason' => $c['reason'], 'ids' => []];
            $groups[$key]['ids'][] = (int) $id;
        }

        return array_values($groups);
    }

    /** @return array<string, mixed> */
    protected function fail(string $code, string $message, bool $dryRun): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'dry_run' => $dryRun];
    }
}
