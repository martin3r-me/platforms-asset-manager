<?php

namespace Platform\AssetManager\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Platform\AssetManager\Models\AssetBillingDocument;
use Platform\AssetManager\Models\AssetBillingProfile;
use Platform\AssetManager\Models\AssetBillingRun;
use RuntimeException;

/**
 * „Welche Weiterberechnungs-Rechnungen sind schon gestellt?“ (#1107) — profilübergreifend, je Monat.
 *
 * Zwei Wege, absichtlich getrennt:
 *
 * - {@see overview()} liest **nur die Datenbank**: Läufe ({@see AssetBillingRun}) plus den zuletzt
 *   abgeglichenen easybill-Stand ({@see AssetBillingDocument}). Drei Abfragen, egal wie viele Zeilen —
 *   die Seite und das MCP-Tool fragen dabei nie bei easybill nach.
 * - {@see reconcile()} gleicht per Knopf mit easybill ab, **nur lesend**: Rechnungen an den Kunden
 *   des Profils mit dessen Artikelnummer (so werden auch von Hand gestellte gefunden) plus die Belege
 *   der Läufe. In easybill wird dabei nichts geändert.
 */
class BillingOverviewService
{
    /** Wie viele Monate die Abdeckungs-Matrix zeigt (laufender Monat + 11 davor). */
    public const MATRIX_MONTHS = 12;

    /**
     * Zustand einer Zeile — aus easybill-Stand (falls abgeglichen) und Lauf-Status.
     *
     * @var array<string, array{label: string, color: string}>
     */
    public const STATES = [
        'paid'           => ['label' => 'bezahlt',            'color' => 'emerald'],
        'partially_paid' => ['label' => 'teilweise bezahlt',  'color' => 'sky'],
        'sent'           => ['label' => 'versendet',          'color' => 'indigo'],
        'final'          => ['label' => 'festgeschrieben',    'color' => 'sky'],
        'draft'          => ['label' => 'Entwurf in easybill', 'color' => 'amber'],
        'created'        => ['label' => 'angelegt (nicht abgeglichen)', 'color' => 'gray'],
        'pending'        => ['label' => 'unklar',             'color' => 'orange'],
        'failed'         => ['label' => 'fehlgeschlagen',     'color' => 'red'],
        'discarded'      => ['label' => 'verworfen',          'color' => 'gray'],
        'cancelled'      => ['label' => 'storniert',          'color' => 'gray'],
        'deleted'        => ['label' => 'in easybill gelöscht', 'color' => 'gray'],
    ];

    /** Zustände, die als „Rechnung für den Monat liegt vor“ zählen — in dieser Rangfolge. */
    public const BILLED_STATES = ['paid', 'partially_paid', 'sent', 'final', 'created', 'draft'];

    /**
     * Zustand einer Matrix-Zelle (Profil × Monat), zusätzlich zu den BILLED_STATES und `pending`.
     *
     * @var array<string, array{label: string, color: string}>
     */
    public const CELL_STATES = [
        'missing' => ['label' => 'fehlt',             'color' => 'red'],
        'open'    => ['label' => 'laufender Monat',   'color' => 'gray'],
        'none'    => ['label' => 'vor dem ersten Beleg', 'color' => 'gray'],
    ];

    public function __construct(protected BillingRunService $runs) {}

    // ---- Lesen (nur Datenbank) ----------------------------------------------------------------

    /**
     * @param array{profile_id?: int|null, period?: string|null, status?: string|null} $filters
     *
     * @return array{
     *     periods: array<string, string>,
     *     profiles: list<array<string, mixed>>,
     *     rows: list<array<string, mixed>>,
     *     checked_at: Carbon|null,
     *     totals: array{rows: int, billed_net_cents: int}
     * }
     */
    public function overview(int $teamId, array $filters = []): array
    {
        $profileFilter = ! empty($filters['profile_id']) ? (int) $filters['profile_id'] : null;
        $periodFilter  = preg_match('/^\d{4}-\d{2}$/', (string) ($filters['period'] ?? '')) === 1 ? $filters['period'] : null;
        $statusFilter  = (string) ($filters['status'] ?? '');

        $profiles = AssetBillingProfile::query()
            ->where('team_id', $teamId)
            ->when($profileFilter, fn ($q) => $q->whereKey($profileFilter))
            ->orderByDesc('active')
            ->orderBy('name')
            ->get(['id', 'team_id', 'tenant_id', 'name', 'easybill_customer_id', 'easybill_customer_name', 'commerce_sku', 'active']);

        $ids = $profiles->pluck('id')->all();

        // Ohne `snapshot`: der trägt die ganze Trägerliste und wird hier nicht gebraucht.
        $runs = $ids === [] ? collect() : AssetBillingRun::query()
            ->withoutTenantScope()
            ->whereIn('billing_profile_id', $ids)
            ->orderByDesc('id')
            ->get(['id', 'billing_profile_id', 'period', 'quantity', 'unit_price_cents', 'total_net_cents', 'currency',
                'status', 'easybill_document_id', 'easybill_attachment_id', 'error', 'user_id', 'created_at', 'updated_at']);

        $documents = $ids === [] ? collect() : AssetBillingDocument::query()
            ->withoutTenantScope()
            ->whereIn('billing_profile_id', $ids)
            ->get();

        $rows = $this->buildRows($profiles, $runs, $documents);

        $periods = $this->matrixPeriods();
        $matrix  = [];

        foreach ($profiles as $profile) {
            $own   = array_values(array_filter($rows, fn ($r) => $r['profile_id'] === $profile->id));
            $first = $own === [] ? null : min(array_column($own, 'period'));

            $cells   = [];
            $missing = [];
            foreach (array_keys($periods) as $period) {
                $cells[$period] = $this->cell($own, $period, $first);
                if ($cells[$period]['state'] === 'missing') {
                    $missing[] = $period;
                }
            }

            $matrix[] = [
                'id'       => $profile->id,
                'name'     => $profile->name,
                'customer' => $profile->easybill_customer_name,
                'active'   => (bool) $profile->active,
                'cells'    => $cells,
                'missing'  => $missing,
            ];
        }

        $filtered = array_values(array_filter($rows, function (array $row) use ($periodFilter, $statusFilter) {
            if ($periodFilter !== null && $row['period'] !== $periodFilter) {
                return false;
            }
            if ($statusFilter === 'billed') {
                return in_array($row['state'], self::BILLED_STATES, true);
            }

            return $statusFilter === '' || $row['state'] === $statusFilter;
        }));

        $checkedAt = $documents->max('checked_at');

        return [
            'periods'    => $periods,
            'profiles'   => $matrix,
            'rows'       => $filtered,
            'checked_at' => $checkedAt ? Carbon::parse($checkedAt) : null,
            'totals'     => [
                'rows'             => count($filtered),
                'billed_net_cents' => array_sum(array_map(
                    fn ($r) => in_array($r['state'], self::BILLED_STATES, true) ? (int) $r['total_net_cents'] : 0,
                    $filtered,
                )),
            ],
        ];
    }

    /**
     * Eine Zeile je Lauf (mit seinem easybill-Stand) und je von Hand gestelltem Beleg.
     *
     * @return list<array<string, mixed>>
     */
    protected function buildRows(Collection $profiles, Collection $runs, Collection $documents): array
    {
        $profilesById = $profiles->keyBy('id');
        $docsByKey    = [];
        foreach ($documents as $doc) {
            $docsByKey[$doc->billing_profile_id . ':' . $doc->easybill_document_id] = $doc;
        }

        $rows = [];
        $used = [];

        foreach ($runs as $run) {
            $doc = null;
            if ($run->easybill_document_id) {
                $key = $run->billing_profile_id . ':' . $run->easybill_document_id;
                $doc = $docsByKey[$key] ?? null;
                $used[$key] = true;
            }
            $rows[] = $this->row($profilesById[$run->billing_profile_id], $run, $doc);
        }

        foreach ($docsByKey as $key => $doc) {
            if (! isset($used[$key])) {
                $rows[] = $this->row($profilesById[$doc->billing_profile_id], null, $doc);
            }
        }

        usort($rows, fn ($a, $b) => [$b['period'], $a['profile'], $b['sort']] <=> [$a['period'], $b['profile'], $a['sort']]);

        return array_map(function ($row) {
            unset($row['sort']);

            return $row;
        }, $rows);
    }

    /** @return array<string, mixed> */
    protected function row(AssetBillingProfile $profile, ?AssetBillingRun $run, ?AssetBillingDocument $doc): array
    {
        $state      = $this->state($run, $doc);
        $documentId = $run?->easybill_document_id ?: $doc?->easybill_document_id;
        $period     = (string) ($run?->period ?? $doc?->period ?? '');

        return [
            'profile_id'           => $profile->id,
            'profile'              => $profile->name,
            'customer'             => $profile->easybill_customer_name,
            'period'               => $period,
            'period_label'         => $period !== '' ? $this->runs->periodLabel($period) : '—',
            'source'               => $run ? AssetBillingDocument::SOURCE_RUN : AssetBillingDocument::SOURCE_EXTERNAL,
            'run_id'               => $run?->id,
            'run_status'           => $run?->status,
            'run_error'            => $run?->error,
            'created_at'           => $run?->created_at ?? null,
            'quantity'             => $run ? (int) $run->quantity : $doc?->quantity,
            'total_net_cents'      => $run ? (int) $run->total_net_cents : (int) $doc?->amount_net_cents,
            'currency'             => $run?->currency ?: 'EUR',
            'attachment_id'        => $run?->easybill_attachment_id,
            'easybill_document_id' => $documentId ? (int) $documentId : null,
            'document_url'         => $documentId ? 'https://app.easybill.de/documents/' . $documentId : null,
            'number'               => $doc?->number,
            'easybill_state'       => $doc?->state,
            'is_sent'              => (bool) $doc?->is_sent,
            'document_date'        => $doc?->document_date,
            'due_date'             => $doc?->due_date,
            'paid_at'              => $doc?->paid_at,
            'paid_amount_cents'    => (int) $doc?->paid_amount_cents,
            'amount_gross_cents'   => $doc ? (int) $doc->amount_gross_cents : null,
            'checked_at'           => $doc?->checked_at,
            'state'                => $state,
            'state_label'          => self::STATES[$state]['label'],
            'state_color'          => self::STATES[$state]['color'],
            'sort'                 => $run?->id ?? 0,
        ];
    }

    /** Der angezeigte Zustand: der abgeglichene easybill-Stand gewinnt, sonst der Lauf-Status. */
    protected function state(?AssetBillingRun $run, ?AssetBillingDocument $doc): string
    {
        if ($doc !== null) {
            return match (true) {
                $doc->state === AssetBillingDocument::STATE_DELETED   => 'deleted',
                $doc->state === AssetBillingDocument::STATE_CANCELLED => 'cancelled',
                $doc->state === AssetBillingDocument::STATE_DRAFT     => 'draft',
                $doc->paid_at !== null
                    || ($doc->paid_amount_cents > 0 && $doc->paid_amount_cents >= $doc->amount_gross_cents) => 'paid',
                $doc->paid_amount_cents > 0 => 'partially_paid',
                $doc->is_sent               => 'sent',
                default                     => 'final',
            };
        }

        return match ($run?->status) {
            AssetBillingRun::STATUS_FAILED    => 'failed',
            AssetBillingRun::STATUS_PENDING   => 'pending',
            AssetBillingRun::STATUS_DISCARDED => 'discarded',
            default                           => 'created',
        };
    }

    /**
     * Zelle Profil × Monat. Mehr als eine gültige Rechnung im selben Monat wird als `double` markiert —
     * das ist genau der teure Fehler, den die Übersicht sichtbar machen soll.
     *
     * @param list<array<string, mixed>> $rows Zeilen EINES Profils
     *
     * @return array{state: string, label: string, color: string, double: bool, rows: int, number: string|null, document_url: string|null}
     */
    protected function cell(array $rows, string $period, ?string $firstPeriod): array
    {
        $here   = array_values(array_filter($rows, fn ($r) => $r['period'] === $period));
        $billed = array_values(array_filter($here, fn ($r) => in_array($r['state'], self::BILLED_STATES, true)));

        if ($billed !== []) {
            usort($billed, fn ($a, $b) => array_search($a['state'], self::BILLED_STATES, true)
                <=> array_search($b['state'], self::BILLED_STATES, true));
            $best  = $billed[0];
            $state = $best['state'];
            $meta  = self::STATES[$state];
        } else {
            $best  = null;
            $state = match (true) {
                in_array('pending', array_column($here, 'state'), true) => 'pending',
                $period >= Carbon::now()->format('Y-m')                => 'open',
                $firstPeriod === null || $period < $firstPeriod         => 'none',
                default                                                 => 'missing',
            };
            $meta = self::STATES[$state] ?? self::CELL_STATES[$state];
        }

        return [
            'state'        => $state,
            'label'        => $meta['label'],
            'color'        => $meta['color'],
            'double'       => count($billed) > 1,
            'rows'         => count($here),
            'number'       => $best['number'] ?? null,
            'document_url' => $best['document_url'] ?? null,
        ];
    }

    /** @return array<string, string> 'YYYY-MM' => 'Dezember 2026', neuester zuerst */
    public function matrixPeriods(): array
    {
        $periods = [];
        $cursor  = Carbon::now()->startOfMonth();

        for ($i = 0; $i < self::MATRIX_MONTHS; $i++) {
            $key = $cursor->format('Y-m');
            $periods[$key] = $this->runs->periodLabel($key);
            $cursor->subMonthNoOverflow();
        }

        return $periods;
    }

    // ---- Abgleich (lesend gegen easybill) -----------------------------------------------------

    /**
     * Gleicht den easybill-Stand ab und speichert ihn in `asset_billing_documents`. Nur lesend gegen easybill.
     *
     * @return array{profiles: int, documents: int, external: int, deleted: int, errors: list<string>, skipped: list<string>}
     */
    public function reconcile(int $teamId, BillingDocumentSource $source, ?int $profileId = null): array
    {
        if (! $source->isAvailable()) {
            throw new RuntimeException($source->unavailableReason() ?? 'Rechnungssystem nicht verfügbar.');
        }

        $profiles = AssetBillingProfile::query()
            ->where('team_id', $teamId)
            ->when($profileId, fn ($q) => $q->whereKey($profileId))
            ->orderBy('name')
            ->get();

        $result = ['profiles' => 0, 'documents' => 0, 'external' => 0, 'deleted' => 0, 'errors' => [], 'skipped' => []];
        $now    = Carbon::now();

        foreach ($profiles as $profile) {
            if (! $profile->easybill_customer_id) {
                $result['skipped'][] = $profile->name . ': kein easybill-Kunde hinterlegt';
                continue;
            }

            $result['profiles']++;

            $runsByDoc = AssetBillingRun::query()
                ->withoutTenantScope()
                ->where('billing_profile_id', $profile->id)
                ->whereNotNull('easybill_document_id')
                ->orderBy('id')
                ->get(['id', 'easybill_document_id'])
                ->keyBy(fn ($run) => (int) $run->easybill_document_id);

            $article   = $this->normalizeArticle($profile->commerce_sku);
            $listingOk = true;

            try {
                $invoices = $source->customerInvoices((int) $profile->easybill_customer_id);
            } catch (\Throwable $e) {
                $listingOk = false;
                $invoices  = [];
                $result['errors'][] = $profile->name . ': ' . $e->getMessage();
            }

            $records = [];

            foreach ($invoices as $invoice) {
                $documentId = (int) ($invoice['id'] ?? 0);
                $run        = $runsByDoc->get($documentId);
                $quantity   = $this->articleQuantity($invoice, $article);

                // Fremde Rechnungen an denselben Kunden (Marketing, Domains, …) gehören nicht hierher:
                // ohne Lauf zählt nur, was die Pauschal-Position des Profils trägt.
                if ($documentId === 0 || ($run === null && ($article === '' || $quantity === null))) {
                    continue;
                }

                $records[$documentId] = $this->record($profile, $invoice, $run?->id, $quantity, $now);
            }

            // Belege der Läufe, die die Kundenliste nicht (mehr) führt — einzeln nachsehen.
            foreach ($runsByDoc as $documentId => $run) {
                if (isset($records[$documentId])) {
                    continue;
                }

                $document = $source->document((int) $documentId);

                if (is_array($document)) {
                    $records[$documentId] = $this->record($profile, $document, $run->id, $this->articleQuantity($document, $article), $now);
                } elseif ($document === false) {
                    $records[$documentId] = $this->deletedRecord($profile, (int) $documentId, $run->id, $now);
                    $result['deleted']++;
                }
                // null = unbekannt: der alte Stand bleibt stehen, nichts wird gefolgert.
            }

            if ($records !== []) {
                AssetBillingDocument::query()->withoutTenantScope()->upsert(
                    array_values($records),
                    ['billing_profile_id', 'easybill_document_id'],
                    ['team_id', 'tenant_id', 'billing_run_id', 'period', 'number', 'state', 'is_sent', 'document_date',
                        'due_date', 'paid_at', 'amount_net_cents', 'amount_gross_cents', 'paid_amount_cents', 'quantity',
                        'source', 'checked_at', 'updated_at'],
                );
            }

            // Nur bei vollständig gelesener Liste: ein früher gefundener Handbeleg, der nicht mehr drinsteht,
            // ist in easybill gelöscht. Bei einer gescheiterten Liste wird nichts gefolgert.
            if ($listingOk) {
                $result['deleted'] += AssetBillingDocument::query()
                    ->withoutTenantScope()
                    ->where('billing_profile_id', $profile->id)
                    ->where('source', AssetBillingDocument::SOURCE_EXTERNAL)
                    ->where('state', '!=', AssetBillingDocument::STATE_DELETED)
                    ->when($records !== [], fn ($q) => $q->whereNotIn('easybill_document_id', array_keys($records)))
                    ->update(['state' => AssetBillingDocument::STATE_DELETED, 'checked_at' => $now, 'updated_at' => $now]);
            }

            $result['documents'] += count($records);
            $result['external']  += count(array_filter($records, fn ($r) => $r['source'] === AssetBillingDocument::SOURCE_EXTERNAL));
        }

        return $result;
    }

    /**
     * Eine easybill-Rechnung in der Form der Spiegeltabelle — Rohwerte, weil `upsert()` keine Casts anwendet.
     *
     * @param array<string, mixed> $doc
     *
     * @return array<string, mixed>
     */
    public function record(AssetBillingProfile $profile, array $doc, ?int $runId, ?int $quantity, Carbon $now): array
    {
        $state = match (true) {
            ! empty($doc['cancel_id']) => AssetBillingDocument::STATE_CANCELLED,
            ! empty($doc['is_draft'])  => AssetBillingDocument::STATE_DRAFT,
            default                    => AssetBillingDocument::STATE_FINAL,
        };

        return [
            'team_id'              => $profile->team_id,
            'tenant_id'            => $profile->tenant_id,
            'billing_profile_id'   => $profile->id,
            'billing_run_id'       => $runId,
            'easybill_document_id' => (int) $doc['id'],
            'period'               => $this->periodOf($doc),
            'number'               => filled($doc['number'] ?? null) ? mb_substr((string) $doc['number'], 0, 64) : null,
            'state'                => $state,
            'is_sent'              => ! empty($doc['last_postbox_id']) ? 1 : 0,
            'document_date'        => $this->dateOf($doc['document_date'] ?? null),
            'due_date'             => $this->dateOf($doc['due_date'] ?? null),
            'paid_at'              => $this->dateOf($doc['paid_at'] ?? null),
            'amount_net_cents'     => (int) ($doc['amount_net'] ?? 0),
            'amount_gross_cents'   => (int) ($doc['amount'] ?? 0),
            'paid_amount_cents'    => (int) ($doc['paid_amount'] ?? 0),
            'quantity'             => $quantity,
            'source'               => $runId ? AssetBillingDocument::SOURCE_RUN : AssetBillingDocument::SOURCE_EXTERNAL,
            'checked_at'           => $now->format('Y-m-d H:i:s'),
            'created_at'           => $now->format('Y-m-d H:i:s'),
            'updated_at'           => $now->format('Y-m-d H:i:s'),
        ];
    }

    /** @return array<string, mixed> */
    protected function deletedRecord(AssetBillingProfile $profile, int $documentId, int $runId, Carbon $now): array
    {
        return array_merge($this->record($profile, ['id' => $documentId], $runId, null, $now), [
            'state' => AssetBillingDocument::STATE_DELETED,
        ]);
    }

    /**
     * Abrechnungsmonat eines Belegs: Leistungszeitraum vor Belegdatum. Das Belegdatum taugt nicht als
     * erste Wahl — easybill setzt es beim Festschreiben teils auf den Tag des Festschreibens.
     *
     * @param array<string, mixed> $doc
     */
    public function periodOf(array $doc): ?string
    {
        $service = (array) ($doc['service_date'] ?? []);

        foreach ([$service['date_from'] ?? null, $service['date'] ?? null, $doc['document_date'] ?? null] as $candidate) {
            if (is_string($candidate) && preg_match('/^(\d{4}-\d{2})-\d{2}/', $candidate, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * Menge der Pauschal-Position (Artikelnummer des Profils) — `null`, wenn der Beleg sie nicht trägt.
     *
     * @param array<string, mixed> $doc
     */
    public function articleQuantity(array $doc, string $article): ?int
    {
        if ($article === '') {
            return null;
        }

        $found = null;
        foreach ((array) ($doc['items'] ?? []) as $item) {
            if ($this->normalizeArticle($item['number'] ?? null) === $article) {
                $found = ($found ?? 0) + (int) round((float) ($item['quantity'] ?? 0));
            }
        }

        return $found;
    }

    protected function normalizeArticle(mixed $value): string
    {
        return mb_strtoupper(trim((string) $value));
    }

    protected function dateOf(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }
}
