<?php

/**
 * Klassifizierungs-Abgleich (demo → office) auf Service-Ebene.
 *
 * Geprüft wird, was beim Übertragen zwischen Umgebungen schiefgehen kann:
 *  - Export → Apply ist ein Rundweg: dieselben items auf der Gegenseite ergeben denselben Stand,
 *    und ein zweiter Lauf ändert nichts mehr,
 *  - UPN-Schlüssel unabhängig von Groß-/Kleinschreibung, unbekannte UPNs blockieren nicht,
 *  - eine fehlerhafte Zeile (Ausnahme ohne Grund, unbekannte Kostenstelle) blockiert ALLES,
 *  - das System eines frisch typisierten Funktionskontos überlebt den Typwechsel,
 *  - die Lizenz-Neuverteilung läuft genau EINMAL, nicht je Typgruppe,
 *  - is_active wird nicht übernommen, nur gemeldet,
 *  - ein Regel-Typ ohne Festhalten in der Quelle wird nicht festgehalten.
 *
 * Aufruf: php tests/local/holder-classification.php   (siehe tests/local/bootstrap.php)
 */

require __DIR__ . '/bootstrap.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Platform\AssetManager\Models\AssetHolder;
use Platform\AssetManager\Services\BillableHolderResolver;
use Platform\AssetManager\Services\BillingExclusionService;
use Platform\AssetManager\Services\BillingUnitPriceResolver;
use Platform\AssetManager\Services\HolderClassificationService;
use Platform\AssetManager\Services\HolderClassifier;
use Platform\AssetManager\Services\HolderTypeService;
use Platform\AssetManager\Services\LicenseSeatAllocator;
use Platform\AssetManager\Services\TenantContext;

// --- Minimalschema --------------------------------------------------------
Schema::create('asset_holders', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id')->nullable();
    $t->string('user_principal_name')->nullable();
    $t->string('display_name')->nullable();
    $t->string('email')->nullable();
    $t->string('department')->nullable();
    $t->string('cost_center')->nullable();
    $t->unsignedBigInteger('cost_center_id')->nullable();
    $t->string('holder_type')->default('person');
    $t->boolean('holder_type_pinned')->default(false);
    $t->string('function_system')->nullable();
    $t->boolean('is_active')->default(true);
    $t->timestamp('billing_excluded_at')->nullable();
    $t->string('billing_excluded_reason')->nullable();
    $t->unsignedBigInteger('billing_excluded_by')->nullable();
    $t->timestamps();
});

Schema::create('asset_cost_centers', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id')->nullable();
    $t->unsignedBigInteger('parent_id')->nullable();
    $t->string('code');
    $t->string('name')->nullable();
    $t->boolean('is_active')->default(true);
    $t->timestamps();
});

Schema::create('asset_team_settings', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id')->nullable();
    $t->json('holder_type_rules')->nullable();
    $t->timestamps();
});

Schema::create('asset_license_contract_lines', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id')->nullable();
    $t->string('period_label')->nullable();
    $t->timestamps();
});

Schema::create('asset_user_licenses', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id')->nullable();
    $t->string('sku_id')->nullable();
    $t->string('user_principal_name')->nullable();
    $t->timestamps();
});

Schema::create('asset_billing_profiles', function (Blueprint $t) {
    $t->id();
    $t->unsignedBigInteger('team_id');
    $t->unsignedBigInteger('tenant_id');
    $t->string('name');
    $t->unsignedBigInteger('easybill_customer_id')->nullable();
    $t->string('commerce_sku')->nullable();
    $t->unsignedInteger('fallback_unit_price_cents')->nullable();
    $t->string('basis')->default('licensed');
    $t->boolean('count_external')->default(true);
    $t->json('exclude_domains')->nullable();
    $t->json('exclude_patterns')->nullable();
    $t->unsignedTinyInteger('vat_percent')->nullable();
    $t->string('currency', 3)->default('EUR');
    $t->boolean('active')->default(true);
    $t->timestamps();
});

const TEAM = 7;
const SRC  = 1;   // „demo"
const DST  = 2;   // „office"

TenantContext::forceTenant(SRC);

DB::table('asset_license_contract_lines')->insert(['team_id' => TEAM, 'tenant_id' => DST, 'period_label' => '2026-11']);
DB::table('asset_cost_centers')->insert([
    ['team_id' => TEAM, 'tenant_id' => SRC, 'code' => '1520', 'name' => 'IT'],
    ['team_id' => TEAM, 'tenant_id' => DST, 'code' => '1520', 'name' => 'IT'],
]);

/** Zählt die Allocator-Läufe, statt die echte Periodenrechnung anzuwerfen. */
$allocator = new class extends LicenseSeatAllocator {
    public int $calls = 0;

    public function __construct() {}

    public function allocateForPeriod(int $teamId, int $tenantId, string $periodLabel, bool $dryRun = false): array
    {
        $this->calls++;

        return [];
    }
};

$types     = new HolderTypeService(new HolderClassifier(), $allocator);
$exclusion = app(BillingExclusionService::class);
$service   = new HolderClassificationService($types, $exclusion);

function mk(int $tenant, string $upn, array $attrs = []): AssetHolder
{
    return AssetHolder::withoutTenantScope()->create(array_merge([
        'team_id'             => TEAM,
        'tenant_id'           => $tenant,
        'user_principal_name' => $upn,
        'display_name'        => $upn,
        'holder_type'         => 'person',
        'is_active'           => true,
    ], $attrs));
}

$cc = DB::table('asset_cost_centers')->where('tenant_id', SRC)->value('id');

// --- Quelle („demo") ------------------------------------------------------
mk(SRC, 'kasse@kunde.de', ['holder_type' => 'function', 'holder_type_pinned' => true, 'function_system' => 'Kasse', 'cost_center' => '1520', 'cost_center_id' => $cc]);
mk(SRC, 'admin@kunde.de', ['holder_type' => 'admin', 'holder_type_pinned' => true, 'billing_excluded_at' => now(), 'billing_excluded_reason' => 'Admin']);
mk(SRC, 'ext@kunde.de',   ['holder_type' => 'external', 'holder_type_pinned' => false]);   // Regel-Typ
mk(SRC, 'weg@kunde.de',   ['is_active' => false]);
mk(SRC, 'nur-demo@kunde.de');

// --- Ziel („office"): alles Person, nichts ausgenommen ---------------------
$kasse = mk(DST, 'KASSE@kunde.de');   // andere Schreibweise
$admin = mk(DST, 'admin@kunde.de');
$ext   = mk(DST, 'ext@kunde.de', ['holder_type' => 'external']);
$weg   = mk(DST, 'weg@kunde.de');     // office: noch aktiv
mk(DST, 'nur-office@kunde.de');

// --- Export ---------------------------------------------------------------
$items = $service->export(TEAM, SRC);
check('Export: alle 5 Quell-Träger', 5, count($items));
check('Export only_classified: 4 (ohne nur-demo)', 4, count($service->export(TEAM, SRC, true)));
$kasseRow = collect($items)->firstWhere('upn', 'kasse@kunde.de');
check('Export: System dabei', 'Kasse', $kasseRow['function_system']);
check('Export: Kostenstelle dabei', '1520', $kasseRow['cost_center']);

// --- Vorschau schreibt nicht ----------------------------------------------
TenantContext::forceTenant(DST);
$r = $service->apply(TEAM, DST, $items, true);
check('Vorschau: ok', true, $r['ok']);
check('Vorschau: 2 Träger geändert (weg nur als Hinweis)', 2, $r['summary']['changed']);
check('Vorschau: nur-demo als missing', ['nur-demo@kunde.de'], $r['missing_upns']);
check('Vorschau: is_active nur als Hinweis', true, collect($r['notes'])->contains(fn ($n) => $n['upn'] === 'weg@kunde.de'));
check('Vorschau: schreibt nicht', 'person', $kasse->fresh()->holder_type);
check('Vorschau: kein Allocator-Lauf', 0, $allocator->calls);
check('Regel-Typ ohne Festhalten wird nicht festgehalten', false, collect($r['changes'])->contains('upn', 'ext@kunde.de'));

// --- Fehlerhafte Zeile blockiert alles ------------------------------------
$bad   = $items;
$bad[] = ['upn' => 'nur-office@kunde.de', 'billing_excluded' => true];   // ohne Grund
$r = $service->apply(TEAM, DST, $bad, false);
check('Zeile ohne Grund: ok=false', false, $r['ok']);
check('… 1 Fehler', 1, $r['summary']['errors']);
check('… nichts geschrieben', 'person', $kasse->fresh()->holder_type);

$r = $service->apply(TEAM, DST, [['upn' => 'admin@kunde.de', 'cost_center' => '9999']], false);
check('unbekannte Kostenstelle: ok=false', false, $r['ok']);

$r = $service->apply(TEAM, DST, [['upn' => 'a@kunde.de'], ['upn' => 'A@kunde.de']], true);
check('doppelte UPN: Fehler', 1, $r['summary']['errors']);

// --- Echter Lauf ----------------------------------------------------------
$r = $service->apply(TEAM, DST, $items, false, 99);
check('Lauf: ok', true, $r['ok']);
$k = $kasse->fresh();
check('Lauf: Funktionskonto', 'function', $k->holder_type);
check('Lauf: festgehalten', true, $k->holder_type_pinned);
check('Lauf: System überlebt den Typwechsel', 'Kasse', $k->function_system);
check('Lauf: Kostenstelle mit Ziel-ID', DB::table('asset_cost_centers')->where('tenant_id', DST)->value('id'), $k->cost_center_id);
$a = $admin->fresh();
check('Lauf: admin', 'admin', $a->holder_type);
check('Lauf: ausgenommen mit Grund', 'Admin', $a->billing_excluded_reason);
check('Lauf: Urheber gesetzt', 99, (int) $a->billing_excluded_by);
check('Lauf: is_active NICHT übernommen', true, $weg->fresh()->is_active);
check('Lauf: Regel-Typ bleibt unfestgehalten', false, $ext->fresh()->holder_type_pinned);
check('Lauf: Neuverteilung GENAU EINMAL', 1, $allocator->calls);
check('Lauf: meldet Neuverteilung', true, $r['redistributed']);

// --- Zweiter Lauf: idempotent ---------------------------------------------
$allocator->calls = 0;
$r = $service->apply(TEAM, DST, $items, false);
check('zweiter Lauf: 0 geändert', 0, $r['summary']['changed']);
check('zweiter Lauf: keine Neuverteilung', 0, $allocator->calls);

// --- Rundweg: Ziel-Export entspricht der Quelle ----------------------------
$strip = fn (array $rows) => collect($rows)
    ->reject(fn ($r) => in_array(strtolower($r['upn']), ['nur-demo@kunde.de', 'nur-office@kunde.de', 'weg@kunde.de'], true))
    ->map(fn ($r) => [strtolower($r['upn']), $r['holder_type'], $r['holder_type_pinned'], $r['function_system'], $r['billing_excluded'], $r['billing_exclusion_reason'], $r['cost_center']])
    ->sortBy(0)->values()->all();
check('Rundweg: Ziel = Quelle', $strip($service->export(TEAM, SRC)), $strip($service->export(TEAM, DST)));

// --- Wechsel weg von function nullt das System ----------------------------
$r = $service->apply(TEAM, DST, [['upn' => 'kasse@kunde.de', 'holder_type' => 'service', 'function_system' => 'Kasse']], false);
check('function -> service: ok', true, $r['ok']);
check('… System genullt', null, $kasse->fresh()->function_system);
check('… Hinweis: System ignoriert', true, collect($r['notes'])->contains(fn ($n) => str_contains($n['note'], 'function_system')));

check_summary();
