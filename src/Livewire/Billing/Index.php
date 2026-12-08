<?php

namespace Platform\AssetManager\Livewire\Billing;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Platform\AssetManager\Concerns\AuthorizesTeamRole;
use Platform\AssetManager\Concerns\ResolvesCurrentTeam;
use Platform\AssetManager\Models\AssetBillingProfile;
use Platform\AssetManager\Models\AssetBillingRun;
use Platform\AssetManager\Services\BillableHolderResolver;
use Platform\AssetManager\Services\BillingDocumentSource;
use Platform\AssetManager\Services\BillingGateway;
use Platform\AssetManager\Services\BillingOverviewService;
use Platform\AssetManager\Services\BillingRunService;
use Platform\AssetManager\Services\BillingUnitPriceResolver;
use Platform\AssetManager\Services\TenantContext;
use Throwable;
use Platform\AssetManager\Concerns\ValidatesInGerman;

/**
 * Weiterberechnung: Abrechnungsprofile pflegen und daraus Rechnungsentwürfe erzeugen
 * (siehe docs/adr/0021).
 *
 * Die Seite ist bewusst zweigeteilt. Oben die **Regel** (an wen, wofür, für wen), unten der
 * **Lauf** — erst als Vorschau, die nichts sendet, dann als Entwurf. Dass man die Zahl sieht, bevor
 * irgendetwas nach draußen geht, ist der ganze Punkt: eine Kopfpauschale ist ein Produkt aus zwei
 * Zahlen, und wenn eine davon falsch ist, fällt es sonst erst dem Kunden auf.
 */
class Index extends Component
{
    use ResolvesCurrentTeam;
    use AuthorizesTeamRole;
    use ValidatesInGerman;

    /**
     * Wie lange ein in easybill bestätigter Beleg für die **Vorschau** als vorhanden gilt (#977).
     * Die Vorschau läuft bei jedem Roundtrip (Profil wählen, Liste aufklappen, Monat wechseln) und
     * fragte dabei jedes Mal per HTTP nach — für eine Anzeige, die sich selten ändert.
     */
    protected const DOCUMENT_EXISTS_TTL = 300;

    /**
     * `run` = Rechnungslauf eines Profils, `overview` = profilübergreifende Übersicht der gestellten
     * Rechnungen (#1107). Serverseitig und in der URL, damit die Übersicht verlinkbar ist.
     */
    public string $view = 'run';

    /** Filter der Übersicht. */
    public ?int $ovProfileId = null;

    public string $ovPeriod = '';

    public string $ovStatus = '';

    protected $queryString = [
        'view'        => ['except' => 'run'],
        'ovProfileId' => ['except' => null],
        'ovPeriod'    => ['except' => ''],
        'ovStatus'    => ['except' => ''],
    ];

    /** Profil, dessen Lauf gerade betrachtet wird. */
    public ?int $selectedProfileId = null;

    public string $period = '';

    public bool $showForm = false;

    public ?int $editingId = null;

    /** Übersprungene Träger sind standardmäßig eingeklappt — sie sind eine Begründung, kein Inhalt. */
    public bool $showSkipped = false;

    /** Aufstellung der abzurechnenden Träger — hinter der Kachel, nicht daneben. */
    public bool $showBillable = false;

    /** Liste der Einzelausnahmen (ADR 0024) — eingeklappt, aber am Profil sichtbar. */
    public bool $showExceptions = false;

    public ?string $flash = null;

    public ?string $error = null;

    // ---- Formularfelder ----------------------------------------------------------------------

    public string $fName = '';

    public ?string $fCustomerId = null;

    public string $fCustomerName = '';

    public string $fOrderNumber = '';

    public string $fBuyerReference = '';

    public ?string $fDueInDays = null;

    public string $fSku = '';

    public ?string $fFallbackPrice = null;

    public string $fBasis = AssetBillingProfile::BASIS_LICENSED;

    public string $fExcludeDomains = '';

    /**
     * Zählen Externe mit (ADR 0024)? Default `true` — das ist das Verhalten jedes vor ADR 0024
     * angelegten Profils; ein neues Profil soll sich nicht anders verhalten als das bestehende
     * daneben, nur weil es später entstanden ist.
     */
    public bool $fCountExternal = true;

    /**
     * Ausschlussmuster als kommagetrennte Textbausteine — im UI absichtlich auf „UPN enthält" (die
     * Fallgruppe Test-/technische Konten) verkürzt. Das gespeicherte Format kann mehr
     * ({@see AssetBillingProfile::MATCH_MODES}); reichere Muster werden beim Speichern **erhalten**,
     * nicht von dieser Vereinfachung überschrieben.
     */
    public string $fExcludePatterns = '';

    public ?string $fVat = '19';

    public bool $fActive = true;

    public function mount(BillingRunService $runs): void
    {
        $this->period = $runs->normalizePeriod(null);

        $this->selectedProfileId = AssetBillingProfile::query()
            ->where('team_id', $this->teamId())
            ->where('active', true)
            ->value('id');
    }

    protected function canManage(): bool
    {
        return $this->isTeamOwnerOrAdmin(Auth::user());
    }

    protected function activeTenantId(): int
    {
        return TenantContext::resolveForWrite($this->teamId(), (int) Auth::id());
    }

    // ---- Profil pflegen ----------------------------------------------------------------------

    public function startCreate(): void
    {
        abort_unless($this->canManage(), 403);

        $this->resetForm();
        $this->showForm = true;
    }

    public function startEdit(int $id): void
    {
        abort_unless($this->canManage(), 403);

        $profile = $this->profileOrFail($id);

        $this->editingId       = $profile->id;
        $this->fName           = $profile->name;
        $this->fCustomerId     = $profile->easybill_customer_id ? (string) $profile->easybill_customer_id : null;
        $this->fCustomerName   = (string) $profile->easybill_customer_name;
        $this->fOrderNumber    = (string) $profile->order_number;
        $this->fBuyerReference = (string) $profile->buyer_reference;
        $this->fDueInDays      = $profile->due_in_days !== null ? (string) $profile->due_in_days : null;
        $this->fSku            = (string) $profile->commerce_sku;
        $this->fFallbackPrice  = $profile->fallback_unit_price_cents !== null
            ? number_format($profile->fallback_unit_price_cents / 100, 2, '.', '')
            : null;
        $this->fBasis          = $profile->basis;
        $this->fExcludeDomains = implode(', ', $profile->normalizedExcludeDomains());
        $this->fCountExternal  = $profile->countsExternal();
        $this->fExcludePatterns = implode(', ', array_column($this->simplePatterns($profile), 'value'));
        $this->fVat            = $profile->vat_percent !== null ? (string) $profile->vat_percent : null;
        $this->fActive         = (bool) $profile->active;
        $this->showForm        = true;
    }

    public function cancelForm(): void
    {
        $this->resetForm();
        $this->showForm = false;
    }

    public function saveProfile(BillingGateway $gateway): void
    {
        abort_unless($this->canManage(), 403);

        $this->validate([
            'fName'          => 'required|string|max:255',
            'fCustomerId'    => 'nullable|numeric',
            'fSku'           => 'nullable|string|max:64',
            'fFallbackPrice' => 'nullable|numeric|gt:0',
            'fBasis'         => 'required|in:' . implode(',', AssetBillingProfile::BASES),
            'fVat'           => 'nullable|integer|min:0|max:100',
            'fOrderNumber'   => 'nullable|string|max:255',
            'fBuyerReference' => 'nullable|string|max:255',
            'fDueInDays'     => 'nullable|integer|min:0|max:365',
        ], [], [
            'fName'          => 'Name',
            'fCustomerId'    => 'easybill-Kundennummer',
            'fSku'           => 'Artikelnummer',
            'fFallbackPrice' => 'Rückfallpreis',
            'fBasis'         => 'Zählregel',
            'fVat'           => 'Steuersatz',
            'fOrderNumber'   => 'Auftragsnummer',
            'fBuyerReference' => 'Käuferreferenz',
            'fDueInDays'     => 'Zahlungsziel',
        ]);

        // Eingegeben wird meist die Kundennummer vom easybill-Kundenblatt (6010200), gebraucht wird
        // die interne ID (2636491004). Hier aufzulösen ist der einzige Moment, in dem ein Mensch
        // danebensteht — beim Rechnungslauf wäre daraus ein „Kunde nicht gefunden" ohne Hinweis
        // darauf, welche der beiden Zahlen gemeint war.
        $customerId   = $this->fCustomerId !== null && $this->fCustomerId !== '' ? (int) $this->fCustomerId : null;
        $customerName = $this->fCustomerName ?: null;

        if ($customerId !== null && $gateway->isAvailable()) {
            $customer = $gateway->findCustomer((string) $this->fCustomerId);

            if ($customer === null) {
                $this->addError('fCustomerId', 'In easybill nicht gefunden — weder als Kunden-ID noch als Kundennummer.');

                return;
            }

            $customerId = $customer['id'];
            // Bezeichnung nur füllen, wenn nichts eingetragen ist: eine bewusst gewählte behält Vorrang.
            $customerName ??= $customer['name'] ?: null;
        }

        $domains = collect(preg_split('/[\s,;]+/', $this->fExcludeDomains) ?: [])
            ->map(fn ($d) => strtolower(trim($d)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        // Muster: die einfache Form aus dem Feld neu aufbauen, reichere Muster (andere Felder oder
        // Vergleichsarten) unangetastet stehen lassen. Ohne diese Trennung würde ein Speichern der
        // Maske eine per Regelpflege eingetragene `email suffix`-Regel stillschweigend löschen.
        $existing = $this->editingId ? $this->profileOrFail($this->editingId) : null;
        $keptPatterns = $existing
            ? array_values(array_filter(
                $existing->normalizedExcludePatterns(),
                fn (array $rule) => ! ($rule['field'] === 'upn' && $rule['match'] === 'contains'),
            ))
            : [];

        $simplePatterns = collect(preg_split('/[,;]+/', $this->fExcludePatterns) ?: [])
            ->map(fn ($value) => mb_strtolower(trim((string) $value)))
            ->filter()
            ->unique()
            ->map(fn ($value) => ['field' => 'upn', 'match' => 'contains', 'value' => $value, 'label' => null])
            ->values()
            ->all();

        $patterns = array_merge($keptPatterns, $simplePatterns);

        $attributes = [
            'name'                   => $this->fName,
            'easybill_customer_id'   => $customerId,
            'easybill_customer_name' => $customerName,
            'order_number'           => $this->fOrderNumber ?: null,
            // Getrimmt, weil die Referenz beim Kunden maschinell zugeordnet wird (E-Rechnung) — ein
            // mitkopiertes Leerzeichen wäre dort eine andere Referenz.
            'buyer_reference'        => trim($this->fBuyerReference) ?: null,
            'due_in_days'            => $this->fDueInDays !== null && $this->fDueInDays !== ''
                ? (int) $this->fDueInDays
                : null,
            'commerce_sku'           => $this->fSku ?: null,
            // Der Rückfallpreis wird in Euro eingegeben und in Cent gehalten — die Umrechnung
            // gehört an die Eingabe, damit im Rest des Ablaufs nur noch Cent vorkommt.
            'fallback_unit_price_cents' => $this->fFallbackPrice !== null && $this->fFallbackPrice !== ''
                ? (int) round(((float) $this->fFallbackPrice) * 100)
                : null,
            'basis'           => $this->fBasis,
            'count_external'  => $this->fCountExternal,
            'exclude_domains' => $domains ?: null,
            'exclude_patterns' => $patterns ?: null,
            'vat_percent'     => $this->fVat !== null && $this->fVat !== '' ? (int) $this->fVat : null,
            'active'          => $this->fActive,
        ];

        if ($this->editingId) {
            $this->profileOrFail($this->editingId)->update($attributes);
            $this->flash = 'Profil gespeichert.';
        } else {
            $profile = AssetBillingProfile::create($attributes + [
                'team_id'   => $this->teamId(),
                'tenant_id' => $this->activeTenantId(),
                'currency'  => 'EUR',
            ]);

            $this->selectedProfileId = $profile->id;
            $this->flash = 'Profil angelegt.';
        }

        $this->cancelForm();
    }

    public function selectProfile(int $id): void
    {
        $this->selectedProfileId = $this->profileOrFail($id)->id;
        // Wer in der Übersicht ein Profil in der Sidebar wählt, will dessen Lauf sehen.
        $this->view = 'run';
        $this->showSkipped  = false;
        $this->showBillable = false;
        $this->flash = null;
        $this->error = null;
    }

    // ---- Übersicht gestellter Rechnungen (#1107) ---------------------------------------------

    public function setView(string $view): void
    {
        $this->view  = $view === 'overview' ? 'overview' : 'run';
        $this->flash = null;
        $this->error = null;
    }

    /** Matrix-Zelle angeklickt: Liste auf Profil und Monat einschränken. */
    public function focusCell(int $profileId, string $period): void
    {
        $this->ovProfileId = $this->profileOrFail($profileId)->id;
        $this->ovPeriod    = preg_match('/^\d{4}-\d{2}$/', $period) === 1 ? $period : '';
        $this->ovStatus    = '';
    }

    public function resetOverviewFilters(): void
    {
        $this->ovProfileId = null;
        $this->ovPeriod    = '';
        $this->ovStatus    = '';
    }

    /**
     * Stand aus easybill holen — nur lesend, nur auf Knopfdruck. Die Übersicht selbst liest danach
     * ausschließlich die Datenbank und fragt beim Rendern nie bei easybill nach.
     */
    public function reconcileEasybill(BillingOverviewService $overview, BillingDocumentSource $source): void
    {
        abort_unless($this->canManage(), 403);

        $this->flash = null;
        $this->error = null;

        try {
            $result = $overview->reconcile($this->teamId(), $source, $this->ovProfileId);
        } catch (Throwable $e) {
            $this->error = 'Abgleich mit easybill nicht möglich: ' . $e->getMessage();

            return;
        }

        $this->flash = sprintf('Mit easybill abgeglichen: %d Beleg(e) aus %d Profil(en), davon %d außerhalb des Moduls gestellt%s.',
            $result['documents'], $result['profiles'], $result['external'],
            $result['deleted'] > 0 ? ', ' . $result['deleted'] . ' in easybill gelöscht' : '');

        $problems = array_merge($result['errors'], $result['skipped']);
        if ($problems !== []) {
            $this->error = implode(' · ', $problems);
        }
    }

    // ---- Lauf --------------------------------------------------------------------------------

    public function createDraft(BillingRunService $runs): void
    {
        abort_unless($this->canManage(), 403);

        $profile = $this->profileOrFail((int) $this->selectedProfileId);

        $this->flash = null;
        $this->error = null;

        try {
            $run = $runs->createDraft($profile, $this->period);
        } catch (Throwable $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->flash = 'Entwurf angelegt (easybill #' . $run->easybill_document_id . '). '
            . 'Festschreiben und Versenden passieren in easybill.';
    }

    /** Aufstellung (PDF) erneut an den easybill-Beleg hängen (#971). */
    public function reattachStatement(int $runId, BillingRunService $runs): void
    {
        abort_unless($this->canManage(), 403);

        $run = AssetBillingRun::query()
            ->where('team_id', $this->teamId())
            ->findOrFail($runId);

        $this->error = null;
        $this->flash = $runs->reattachStatement($run)
            ? 'Aufstellung an den Beleg angehängt.'
            : null;
        if ($this->flash === null) {
            $this->error = 'Die Aufstellung konnte wieder nicht angehängt werden — bitte in easybill von Hand anhängen.';
        }
    }

    /**
     * Einen unklar ausgegangenen Versuch freigeben (#940) — erst nachdem in easybill nachgesehen
     * wurde, dass dort kein Beleg liegt. Danach ist der Monat wieder frei.
     */
    public function releasePendingRun(int $runId, BillingRunService $runs): void
    {
        abort_unless($this->canManage(), 403);

        $run = AssetBillingRun::query()
            ->where('team_id', $this->teamId())
            ->findOrFail($runId);

        $runs->releasePending($run, Auth::id());

        $this->error = null;
        $this->flash = 'Versuch freigegeben — der Monat kann neu abgerechnet werden.';
    }

    /**
     * Die im Formular abbildbaren Muster eines Profils — `upn contains`, nichts sonst.
     *
     * @return array<int, array{field: string, match: string, value: string, label: string|null}>
     */
    protected function simplePatterns(AssetBillingProfile $profile): array
    {
        return array_values(array_filter(
            $profile->normalizedExcludePatterns(),
            fn (array $rule) => $rule['field'] === 'upn' && $rule['match'] === 'contains',
        ));
    }

    protected function profileOrFail(int $id): AssetBillingProfile
    {
        return AssetBillingProfile::query()
            ->where('team_id', $this->teamId())
            ->findOrFail($id);
    }

    protected function resetForm(): void
    {
        $this->editingId       = null;
        $this->fName           = '';
        $this->fCustomerId     = null;
        $this->fCustomerName   = '';
        $this->fOrderNumber    = '';
        $this->fBuyerReference = '';
        $this->fDueInDays      = null;
        $this->fSku            = '';
        $this->fFallbackPrice  = null;
        $this->fBasis          = AssetBillingProfile::BASIS_LICENSED;
        $this->fExcludeDomains = '';
        $this->fCountExternal  = true;
        $this->fExcludePatterns = '';
        $this->fVat            = '19';
        $this->fActive         = true;
        $this->resetValidation();
    }

    /**
     * Der Lauf-Service für die **Anzeige**: identisch mit dem aus dem Container, nur dass die
     * Existenzprüfung des easybill-Belegs kurz gecacht wird (#977).
     *
     * Die Sicherheitslogik aus #940 bleibt davon unberührt, weil sie hier nicht läuft:
     * {@see createDraft()} bekommt den Service ungecacht aus dem Container und prüft innerhalb der
     * Sperre live. Gecacht wird außerdem nur ein „vorhanden" — die vorsichtige Richtung: ein in easybill
     * gelöschter Beleg blockiert die Vorschau höchstens ein paar Minuten länger, nie umgekehrt. „Weg"
     * (der Lauf wird verworfen) und „unklar" gehen jedes Mal live durch.
     */
    protected function previewRuns(BillingGateway $gateway): BillingRunService
    {
        return new BillingRunService(
            app(BillableHolderResolver::class),
            app(BillingUnitPriceResolver::class),
            static::cachingExistenceGateway($gateway, $this->teamId(), self::DOCUMENT_EXISTS_TTL),
        );
    }

    /** Hülle um das Gateway, die ein bestätigtes `documentExists() === true` für $ttl Sekunden merkt. */
    protected static function cachingExistenceGateway(BillingGateway $inner, int $teamId, int $ttl): BillingGateway
    {
        return new class($inner, $teamId, $ttl) implements BillingGateway {
            public function __construct(
                private BillingGateway $inner,
                private int $teamId,
                private int $ttl,
            ) {}

            public function documentExists(int $documentId): ?bool
            {
                // Je Team: verschiedene Teams können verschiedene easybill-Konten haben.
                $key = "asset-manager:billing:document-exists:{$this->teamId}:{$documentId}";

                if (Cache::get($key) === true) {
                    return true;
                }

                $exists = $this->inner->documentExists($documentId);

                if ($exists === true) {
                    Cache::put($key, true, $this->ttl);
                } else {
                    Cache::forget($key);
                }

                return $exists;
            }

            public function isAvailable(): bool { return $this->inner->isAvailable(); }
            public function unavailableReason(): ?string { return $this->inner->unavailableReason(); }
            public function createDraftInvoice(array $document): int { return $this->inner->createDraftInvoice($document); }
            public function documentUrl(int $documentId): ?string { return $this->inner->documentUrl($documentId); }
            public function attachToDocument(int $documentId, string $filename, string $content): ?int
            {
                return $this->inner->attachToDocument($documentId, $filename, $content);
            }
            public function findCustomer(string $idOrNumber): ?array { return $this->inner->findCustomer($idOrNumber); }
        };
    }

    public function render(BillingRunService $runs, BillingGateway $gateway)
    {
        $teamId = $this->teamId();

        $profiles = AssetBillingProfile::query()
            ->where('team_id', $teamId)
            ->orderByDesc('active')
            ->orderBy('name')
            ->get();

        if ($this->view === 'overview') {
            return $this->renderOverview($profiles, $runs, $gateway);
        }

        $selected = $this->selectedProfileId
            ? $profiles->firstWhere('id', $this->selectedProfileId)
            : null;

        $preview = $selected ? $this->previewRuns($gateway)->preview($selected, $this->period) : null;

        // Die Einzelausnahmen (ADR 0024) werden am Profil aggregiert, obwohl sie am Träger leben:
        // die Zählregel soll an EINER Stelle vollständig lesbar bleiben. Dazu gehört die Frage, wie
        // viele der Ausnahmen überhaupt Geld bewegen — eine Ausnahme an jemandem ohne Lizenz sieht
        // in der Liste gleich aus, wirkt aber nicht. Gerechnet wird mit derselben Regel wie der
        // Lauf, mit übersteuerten Ausnahmen.
        $exceptions      = $preview['exceptions'] ?? [];
        $exceptionEffect = null;

        if ($selected && $exceptions !== []) {
            $without = count(app(BillableHolderResolver::class)
                ->resolve($selected, array_fill_keys(array_column($exceptions, 'id'), false))['principals']);

            $relevant = $without - (int) $preview['quantity'];
            $cents    = $preview['unit_price_cents'];

            $exceptionEffect = [
                'relevant'         => $relevant,
                'quantity_without' => $without,
                'net_cents'        => $cents === null ? null : $relevant * $cents,
                'currency'         => $selected->currency ?: 'EUR',
                // Die älteste Ausnahme ist der Verrottungs-Indikator: steht dort eine dreistellige
                // Tagezahl, hat sie seit über einem Jahr niemand mehr angesehen.
                'oldest_days'      => max(array_map(fn ($e) => (int) ($e['days'] ?? 0), $exceptions)),
            ];
        }

        $recentRuns = $selected
            ? AssetBillingRun::query()
                ->withoutTenantScope()
                ->where('billing_profile_id', $selected->id)
                ->latest('id')
                ->limit(12)
                ->get()
            : collect();

        // Einmal ermitteln, nicht je Zeile: das Gate cacht seine Callbacks nicht, und `currentTeam`
        // ist ein ungecachter Accessor mit eigener Query.
        $canManage = $this->canManage();

        return view('asset-manager::livewire.billing.index', [
            'profiles'          => $profiles,
            'selected'          => $selected,
            'preview'           => $preview,
            'recentRuns'        => $recentRuns,
            'canManage'         => $canManage,
            'gatewayAvailable'  => $gateway->isAvailable(),
            'gatewayReason'     => $gateway->unavailableReason(),
            'periodOptions'     => $runs->selectablePeriods(),
            'periodIsAdvance'   => $runs->isAdvance($this->period),
            'exceptions'        => $exceptions,
            'exceptionEffect'   => $exceptionEffect,
            'overview'          => null,
            'overviewStates'    => [],
        ])->layout('platform::layouts.app');
    }

    /**
     * Die Übersicht ohne Vorschau: keine Zählung, kein easybill-Aufruf — nur die drei Abfragen des
     * {@see BillingOverviewService::overview()} plus die Profilliste der Sidebar.
     */
    protected function renderOverview($profiles, BillingRunService $runs, BillingGateway $gateway)
    {
        $overview = app(BillingOverviewService::class)->overview($this->teamId(), [
            'profile_id' => $this->ovProfileId,
            'period'     => $this->ovPeriod,
            'status'     => $this->ovStatus,
        ]);

        return view('asset-manager::livewire.billing.index', [
            'profiles'          => $profiles,
            'selected'          => $this->selectedProfileId ? $profiles->firstWhere('id', $this->selectedProfileId) : null,
            'preview'           => null,
            'recentRuns'        => collect(),
            'canManage'         => $this->canManage(),
            'gatewayAvailable'  => $gateway->isAvailable(),
            'gatewayReason'     => $gateway->unavailableReason(),
            'periodOptions'     => $runs->selectablePeriods(),
            'periodIsAdvance'   => false,
            'exceptions'        => [],
            'exceptionEffect'   => null,
            'overview'          => $overview,
            'overviewStates'    => BillingOverviewService::STATES,
        ])->layout('platform::layouts.app');
    }
}
