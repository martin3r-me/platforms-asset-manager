<?php

/**
 * Übersicht gestellter Weiterberechnungs-Rechnungen (#1107): Abgleich mit easybill (lesend) und die
 * Übersicht/MCP-Antwort daraus.
 *
 * Nachgebaut ist der echte Stand vom 08.12.2026: Juli von Hand in easybill gestellt (kein Lauf), August bis
 * November über Läufe, dazwischen fehlgeschlagene Versuche, ein gelöschter Entwurf und fremde Rechnungen an
 * denselben Kunden (Marketing-Pauschale), die nicht mitgezählt werden dürfen. easybill ist ein Doppelgänger,
 * der jeden Aufruf mitschreibt — damit ist auch geprüft, dass nur gelesen wird.
 *
 * Aufruf: php tests/local/billing-overview.php   (siehe tests/local/bootstrap.php)
 */

require __DIR__ . '/bootstrap.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Platform\AssetManager\Models\AssetBillingDocument;
use Platform\AssetManager\Services\BillingDocumentSource;
use Platform\AssetManager\Services\BillingOverviewService;
use Platform\AssetManager\Services\ControllingContext;
use Platform\AssetManager\Services\TenantContext;
use Platform\AssetManager\Support\TeamRole;
use Platform\Core\Contracts\ToolContext;

// ---- Schema --------------------------------------------------------------------------------
Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('name')->nullable(); $t->timestamps(); });
Schema::create('asset_tenants', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->string('name'); $t->boolean('is_default')->default(false); $t->timestamps(); $t->softDeletes();
});
Schema::create('asset_tenant_selections', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('user_id'); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('selected_tenant_id')->nullable(); $t->timestamps();
});
Schema::create('asset_team_settings', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable();
    $t->boolean('controlling_enabled')->default(false); $t->timestamps();
});
Schema::create('asset_billing_profiles', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id'); $t->string('name');
    $t->unsignedBigInteger('easybill_customer_id')->nullable(); $t->string('easybill_customer_name')->nullable();
    $t->string('commerce_sku')->nullable(); $t->boolean('active')->default(true); $t->string('currency', 3)->default('EUR');
    $t->timestamps();
});
Schema::create('asset_billing_runs', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id'); $t->unsignedBigInteger('billing_profile_id');
    $t->string('period', 7); $t->unsignedInteger('quantity')->default(0); $t->unsignedInteger('unit_price_cents')->default(0);
    $t->unsignedBigInteger('total_net_cents')->default(0); $t->string('currency', 3)->default('EUR'); $t->string('price_source')->nullable();
    $t->string('status')->default('draft'); $t->unsignedBigInteger('easybill_document_id')->nullable();
    $t->unsignedBigInteger('easybill_attachment_id')->nullable(); $t->json('snapshot')->nullable();
    $t->unsignedInteger('skipped_count')->default(0); $t->text('error')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
    $t->timestamps();
});
// Die echte Migration — inklusive Unique-Index, ohne den der Upsert still Dubletten anlegt.
(require __DIR__ . '/../../database/migrations/2026_12_08_000001_create_asset_billing_documents_table.php')->up();

const TEAM   = 7;
const TENANT = 1;
const CUSTOMER = 2636491004;

DB::table('users')->insert(['id' => 1, 'name' => 'Max']);
DB::table('asset_tenants')->insert(['id' => TENANT, 'team_id' => TEAM, 'name' => 'Broich', 'is_default' => true]);
DB::table('asset_team_settings')->insert(['team_id' => TEAM, 'tenant_id' => TENANT, 'controlling_enabled' => true]);

Carbon::setTestNow('2026-12-08 10:00:00');
TenantContext::forceTenant(TENANT);

DB::table('asset_billing_profiles')->insert([
    ['id' => 1, 'team_id' => TEAM, 'tenant_id' => TENANT, 'name' => 'Broich', 'easybill_customer_id' => CUSTOMER,
        'easybill_customer_name' => 'BHG.BROICHCATERING GMBH', 'commerce_sku' => 'IT-5001', 'active' => true],
    ['id' => 2, 'team_id' => TEAM, 'tenant_id' => TENANT, 'name' => 'Ohne Kunde', 'easybill_customer_id' => null,
        'easybill_customer_name' => null, 'commerce_sku' => 'IT-5001', 'active' => true],
]);

$run = fn (int $id, string $period, string $status, ?int $doc, int $qty, ?string $error = null, ?int $att = 1) => [
    'id' => $id, 'team_id' => TEAM, 'tenant_id' => TENANT, 'billing_profile_id' => 1, 'period' => $period,
    'quantity' => $qty, 'unit_price_cents' => 8000, 'total_net_cents' => $qty * 8000, 'status' => $status,
    'easybill_document_id' => $doc, 'easybill_attachment_id' => $doc ? $att : null, 'error' => $error,
    'snapshot' => json_encode(['principals' => array_fill(0, $qty, 'x@y')]), 'created_at' => $period . '-28 12:00:00',
];
DB::table('asset_billing_runs')->insert([
    $run(10, '2026-08', 'failed', null, 151, 'Kunde unbekannt'),
    $run(11, '2026-08', 'draft', 3669036037, 151),
    $run(12, '2026-09', 'draft', 3686445948, 141),
    $run(13, '2026-10', 'discarded', 3700000001, 143, 'Beleg in easybill gelöscht'),
    $run(14, '2026-10', 'draft', 3713931465, 143, null, null),
    $run(15, '2026-11', 'draft', 3747763256, 143),
    $run(16, '2026-06', 'draft', 3600000099, 150),   // Beleg in easybill gelöscht, Liste führt ihn nicht mehr
]);

/** easybill-Beleg in der Form der API. */
function eb(int $id, ?string $number, string $from, int $qty, array $extra = [], string $sku = 'IT-5001'): array
{
    return array_merge([
        'id' => $id, 'type' => 'INVOICE', 'customer_id' => CUSTOMER, 'number' => $number, 'is_draft' => $number === null,
        'document_date' => $from, 'due_date' => null, 'cancel_id' => null, 'last_postbox_id' => $number ? 1488185054 : null,
        'paid_at' => null, 'paid_amount' => 0, 'amount_net' => $qty * 8000, 'amount' => (int) round($qty * 8000 * 1.19),
        'service_date' => ['type' => 'SERVICE', 'date_from' => $from, 'date_to' => substr($from, 0, 8) . '28'],
        'items' => [['number' => $sku, 'quantity' => $qty, 'single_price_net' => 8000]],
    ], $extra);
}

$source = new class implements BillingDocumentSource {
    public array $invoices = [];
    public array $single = [];
    public array $calls = [];
    public bool $failList = false;
    public function isAvailable(): bool { return true; }
    public function unavailableReason(): ?string { return null; }
    public function customerInvoices(int $customerId): array
    {
        $this->calls[] = 'list:' . $customerId;
        if ($this->failList) {
            throw new RuntimeException('easybill: Zeitüberschreitung');
        }

        return $this->invoices;
    }
    public function document(int $documentId): array|false|null
    {
        $this->calls[] = 'get:' . $documentId;

        return $this->single[$documentId] ?? null;
    }
    public function documentUrl(int $documentId): ?string { return null; }
};

$source->invoices = [
    eb(3639153753, '4100127', '2026-07-01', 151, ['document_date' => '2026-08-07', 'paid_at' => '2026-08-20 00:00:00', 'paid_amount' => 1437520]),
    eb(3669036037, '4100141', '2026-08-01', 151, ['paid_amount' => 500000]),                       // teilweise bezahlt
    eb(3686445948, '4100168', '2026-09-01', 141, ['document_date' => '2026-09-23']),
    eb(3713931465, '4100190', '2026-10-01', 143, ['document_date' => '2026-10-23']),
    eb(3747763256, '4100213', '2026-11-01', 143, ['document_date' => '2026-11-23', 'due_date' => '2026-12-07']),
    eb(3677698430, '4100158', '2026-08-01', 1, [], 'MKT-7000'),                                    // Marketing — gehört nicht dazu
    eb(3800000000, null, '2026-11-01', 140),                                                       // zweiter Entwurf für November (von Hand)
    eb(3900000000, '4100099', '2026-05-01', 150, ['cancel_id' => 42]),                             // storniert
];
$source->single = [3600000099 => false, 3700000001 => false];

$overviewService = app(BillingOverviewService::class);

// ---- Abgleich --------------------------------------------------------------------------------
$result = $overviewService->reconcile(TEAM, $source);

check('Abgleich: ein Profil mit Kunde abgeglichen', 1, $result['profiles']);
check('Abgleich: Profil ohne Kunde übersprungen und gemeldet', 1, count($result['skipped']));
check('Abgleich: Marketing-Rechnung an denselben Kunden nicht übernommen', false,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3677698430)->exists());
check('Abgleich: Juli als von Hand gestellt erkannt', AssetBillingDocument::SOURCE_EXTERNAL,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3639153753)->value('source'));
check('Abgleich: Periode aus Leistungszeitraum, nicht Belegdatum (07.08. → Juli)', '2026-07',
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3639153753)->value('period'));
check('Abgleich: Lauf-Beleg mit Lauf verknüpft', 15,
    (int) AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3747763256)->value('billing_run_id'));
check('Abgleich: Rechnungsnummer übernommen', '4100213',
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3747763256)->value('number'));
check('Abgleich: nicht gelistete Lauf-Belege einzeln nachgesehen (nur GET)', ['list:' . CUSTOMER, 'get:3700000001', 'get:3600000099'],
    $source->calls);
check('Abgleich: 404 → gelöscht', AssetBillingDocument::STATE_DELETED,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3600000099)->value('state'));
check('Abgleich: storniert erkannt', AssetBillingDocument::STATE_CANCELLED,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3900000000)->value('state'));

// Zweiter Lauf: Upsert statt Dubletten.
$before = AssetBillingDocument::withoutTenantScope()->count();
$overviewService->reconcile(TEAM, $source);
check('Abgleich wiederholt: keine Dubletten', $before, AssetBillingDocument::withoutTenantScope()->count());

// ---- Übersicht -------------------------------------------------------------------------------
$queries = 0;
DB::enableQueryLog();
$ov = $overviewService->overview(TEAM);
$queries = count(DB::getQueryLog());
DB::disableQueryLog();
DB::flushQueryLog();

check('Übersicht: drei Abfragen (Profile, Läufe, Belege), kein easybill', 3, $queries);
check('Übersicht: 12 Monate, neuester zuerst', '2026-12', array_key_first($ov['periods']));

$broich = collect($ov['profiles'])->firstWhere('id', 1);
check('Abdeckung Juli: bezahlt (von Hand)', 'paid', $broich['cells']['2026-07']['state']);
check('Abdeckung August: teilweise bezahlt', 'partially_paid', $broich['cells']['2026-08']['state']);
check('Abdeckung Oktober: versendet (verworfener Lauf zählt nicht)', 'sent', $broich['cells']['2026-10']['state']);
check('Abdeckung November: doppelt (Lauf + zweiter Entwurf)', true, $broich['cells']['2026-11']['double']);
check('Abdeckung Dezember: laufender Monat, nicht „fehlt“', 'open', $broich['cells']['2026-12']['state']);
check('Abdeckung Juni: gelöschter Beleg → fehlt', 'missing', $broich['cells']['2026-06']['state']);
check('Abdeckung Mai: nur storniert → fehlt', 'missing', $broich['cells']['2026-05']['state']);
check('Abdeckung Januar: vor dem ersten Beleg, nicht „fehlt“', 'none', $broich['cells']['2026-01']['state']);
check('Fehlende Monate', ['2026-06', '2026-05'], $broich['missing']);

$nov = array_values(array_filter($ov['rows'], fn ($r) => $r['period'] === '2026-11' && $r['run_id'] === 15))[0] ?? null;
check('Zeile November: Nummer + Link', ['4100213', 'https://app.easybill.de/documents/3747763256'], [$nov['number'] ?? null, $nov['document_url'] ?? null]);

$filtered = $overviewService->overview(TEAM, ['period' => '2026-08', 'status' => 'failed']);
check('Filter Periode+Status: nur der fehlgeschlagene Augustlauf', [10], array_column($filtered['rows'], 'run_id'));
check('Filter billed: Summe nur gültiger Rechnungen', 151 * 8000 * 2 + 141 * 8000 + 143 * 8000 * 2 + 140 * 8000,
    $overviewService->overview(TEAM, ['status' => 'billed'])['totals']['billed_net_cents']);

// ---- Liste gescheitert: nichts folgern -------------------------------------------------------
$source->failList = true;
$source->calls    = [];
$r = $overviewService->reconcile(TEAM, $source);
check('Liste gescheitert: Fehler gemeldet', 1, count($r['errors']));
check('Liste gescheitert: Handbeleg Juli bleibt gültig', AssetBillingDocument::STATE_FINAL,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3639153753)->value('state'));

// ---- Handbeleg verschwindet aus vollständiger Liste → gelöscht --------------------------------
$source->failList = false;
$source->invoices = array_values(array_filter($source->invoices, fn ($i) => $i['id'] !== 3800000000));
$overviewService->reconcile(TEAM, $source);
check('Handbeleg aus Liste verschwunden → gelöscht', AssetBillingDocument::STATE_DELETED,
    AssetBillingDocument::withoutTenantScope()->where('easybill_document_id', 3800000000)->value('state'));
check('November danach nicht mehr doppelt', false,
    collect($overviewService->overview(TEAM)['profiles'])->firstWhere('id', 1)['cells']['2026-11']['double']);

// ---- MCP-Tool ----------------------------------------------------------------------------------
$user = new class implements \Illuminate\Contracts\Auth\Authenticatable {
    public int $id = 1;
    public ?int $current_team_id = TEAM;
    public function __get($name) { return $name === 'currentTeam' ? (object) ['id' => $this->current_team_id] : null; }
    public function getAuthIdentifierName(): string { return 'id'; }
    public function getAuthIdentifier(): int { return 1; }
    public function getAuthPassword(): string { return ''; }
    public function getAuthPasswordName(): string { return 'password'; }
    public function getRememberToken(): string { return ''; }
    public function setRememberToken($value): void {}
    public function getRememberTokenName(): string { return 'remember_token'; }
};
$ctx = new ToolContext($user, (object) ['id' => TEAM]);

$tool = function (array $args) use ($ctx): array {
    TenantContext::clearOverride();
    ControllingContext::forget();
    TeamRole::flushResolved();

    return json_decode(json_encode((new \Platform\AssetManager\Tools\Billing\BillingRunsTool())->execute($args, $ctx)->toArray()), true);
};

$r = $tool(['period' => '2026-07']);
check('MCP runs.GET: ok', true, $r['ok'] ?? false);
check('MCP runs.GET Juli: von Hand gestellte Rechnung mit Nummer', [['external', '4100127', 'paid']],
    array_map(fn ($row) => [$row['source'], $row['number'], $row['state']], $r['data']['rows'] ?? []));
check('MCP runs.GET: Stand des Abgleichs mitgeliefert', true, ! empty($r['data']['checked_at']));
check('MCP runs.GET: fehlende Monate je Profil', ['2026-06', '2026-05'],
    collect($r['data']['coverage'] ?? [])->firstWhere('profile_id', 1)['missing_periods'] ?? null);
check('MCP runs.GET: ungültige Periode abgelehnt', 'VALIDATION_ERROR', $tool(['period' => '2026-13'])['error']['code'] ?? null);
check('MCP runs.GET: unbekannter Status abgelehnt', 'VALIDATION_ERROR', $tool(['status' => 'sent_out'])['error']['code'] ?? null);
check('MCP runs.GET: unbekanntes Profil', 'NOT_FOUND', $tool(['profile_id' => 999])['error']['code'] ?? null);

// ---- Livewire-Seite: Übersicht ohne Vorschau, Abgleich nur mit Recht ----------------------------
$gateway = new class implements \Platform\AssetManager\Services\BillingGateway {
    public array $calls = [];
    public function isAvailable(): bool { return true; }
    public function unavailableReason(): ?string { return null; }
    public function createDraftInvoice(array $document): int { $this->calls[] = 'create'; return 1; }
    public function documentUrl(int $documentId): ?string { return null; }
    public function attachToDocument(int $documentId, string $filename, string $content): ?int { $this->calls[] = 'attach'; return null; }
    public function documentExists(int $documentId): ?bool { $this->calls[] = 'exists'; return true; }
    public function findCustomer(string $idOrNumber): ?array { return null; }
};

$page = new class extends \Platform\AssetManager\Livewire\Billing\Index {
    public bool $manage = true;
    protected function teamId(): int { return TEAM; }
    protected function canManage(): bool { return $this->manage; }
};
$page->setView('overview');
$page->ovPeriod = '2026-07';
DB::enableQueryLog();
$data = $page->render(app(\Platform\AssetManager\Services\BillingRunService::class), $gateway)->getData();
$pageQueries = count(DB::getQueryLog());
DB::disableQueryLog();
DB::flushQueryLog();
check('Seite Übersicht: keine Vorschau, kein easybill-Aufruf beim Rendern', [null, []], [$data['preview'], $gateway->calls]);
check('Seite Übersicht: Filter Monat greift', ['2026-07'], array_values(array_unique(array_column($data['overview']['rows'], 'period'))));
check('Seite Übersicht: konstante Abfragen (Sidebar-Profile + Übersicht)', 4, $pageQueries);

$page->focusCell(1, '2026-11');
check('Matrix-Klick setzt Profil + Monat', [1, '2026-11', ''], [$page->ovProfileId, $page->ovPeriod, $page->ovStatus]);

$page->manage = false;
try {
    $page->reconcileEasybill($overviewService, $source);
    $denied = false;
} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
    $denied = $e->getStatusCode() === 403;
}
check('Abgleich ohne Verwaltungsrecht: 403', true, $denied);

$page->manage = true;
$page->resetOverviewFilters();
$page->reconcileEasybill($overviewService, $source);
check('Abgleich über die Seite: Erfolgsmeldung', true, str_starts_with((string) $page->flash, 'Mit easybill abgeglichen:'));

$page->selectProfile(1);
check('Profil in der Sidebar wählen → zurück zum Lauf', 'run', $page->view);

check_summary();
