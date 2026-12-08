<?php

/**
 * Excel-Kostenimport ({@see \Platform\AssetManager\Services\CostExcelImportService}) — Ergänzungen 2026-12-08.
 *
 * Geprüft wird:
 * - das Blatt „Claude“ wird gelesen (Kostenart `claude` wird mitgeseedet, Position je Seat mit Träger + KST),
 * - eine Kostenart, deren Wert aus einer anderen Quelle kommt (Lap+Dock = asset_device), bekommt KEINE
 *   Kostenposition, und eine frühere Import-Zeile dieser Kostenart wird weggeräumt,
 * - KST 1590 landet unter dem Gruppen-Knoten „verwaltung“,
 * - der Probelauf schreibt nichts, die Statistik enthält nur skalare Werte (Ergebnis-Tabelle der UI).
 *
 * Aufruf: php tests/local/cost-excel-import.php   (siehe tests/local/bootstrap.php)
 */

require __DIR__ . '/bootstrap.php';

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\AssetManager\Services\CostExcelImportService;
use Platform\AssetManager\Services\TenantContext;

Schema::create('asset_tenants', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->string('name'); $t->boolean('is_default')->default(false); $t->timestamps();
});
Schema::create('asset_cost_centers', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->string('code')->nullable(); $t->string('name')->nullable();
    $t->unsignedBigInteger('parent_id')->nullable(); $t->unsignedInteger('depth')->default(0); $t->integer('sort_order')->default(0);
    $t->boolean('is_active')->default(true); $t->timestamps(); $t->softDeletes();
});
Schema::create('asset_holders', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->string('user_principal_name')->nullable();
    $t->string('display_name')->nullable(); $t->unsignedBigInteger('cost_center_id')->nullable(); $t->timestamps();
});
Schema::create('asset_cost_types', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->string('key'); $t->string('name');
    $t->integer('sort_order')->default(0); $t->unsignedBigInteger('vendor_default_id')->nullable(); $t->string('system_default')->nullable();
    $t->string('frequency_default')->nullable(); $t->string('allocation_level')->default('person'); $t->string('aggregation_source')->default('cost_line');
    $t->boolean('allow_negative')->default(false); $t->timestamps(); $t->softDeletes();
});
Schema::create('asset_vendors', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->string('name'); $t->timestamps(); $t->softDeletes();
});
Schema::create('asset_cost_lines', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('team_id'); $t->unsignedBigInteger('tenant_id')->nullable(); $t->unsignedBigInteger('cost_type_id')->nullable();
    $t->unsignedBigInteger('vendor_id')->nullable(); $t->unsignedBigInteger('cost_center_id')->nullable(); $t->unsignedBigInteger('assignee_id')->nullable();
    $t->unsignedBigInteger('asset_item_id')->nullable(); $t->string('label'); $t->decimal('amount', 12, 2); $t->string('currency', 3)->default('EUR');
    $t->decimal('fx_rate', 12, 6)->nullable(); $t->string('frequency'); $t->decimal('monthly_amount', 12, 2)->default(0); $t->string('source')->default('manual');
    $t->string('gl_account')->nullable(); $t->string('gl_contra_account')->nullable(); $t->string('debit_credit')->nullable();
    $t->string('accounting_system')->nullable(); $t->decimal('distribution_factor', 12, 6)->nullable();
    $t->string('period_label')->nullable(); $t->date('valid_from')->nullable(); $t->date('valid_to')->nullable(); $t->boolean('active')->default(true);
    $t->string('import_batch_id')->nullable(); $t->string('import_hash', 64)->nullable(); $t->text('raw_data')->nullable(); $t->timestamps(); $t->softDeletes();
});

/** Minimal-.xlsx mit Inline-Strings (Muster tests/local/telephony-seat-import.php). */
function writeXlsx(array $sheets): string
{
    $path = tempnam(sys_get_temp_dir(), 'am-cx-') . '.xlsx';
    $zip  = new \ZipArchive();
    $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $wbSheets = $rels = '';
    $i = 1;
    foreach ($sheets as $name => $rows) {
        $target = 'worksheets/sheet' . $i . '.xml';
        $wbSheets .= '<sheet name="' . htmlspecialchars($name, ENT_XML1) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="' . $target . '"/>';
        $xml = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
        foreach (array_values($rows) as $n => $cells) {
            $xml .= '<row r="' . ($n + 1) . '">';
            foreach (array_values($cells) as $c => $value) {
                if ($value === null) {
                    continue;
                }
                $ref = chr(65 + $c) . ($n + 1);
                $xml .= (is_int($value) || is_float($value))
                    ? '<c r="' . $ref . '"><v>' . $value . '</v></c>'
                    : '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars((string) $value, ENT_XML1) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $zip->addFromString('xl/' . $target, $xml . '</sheetData></worksheet>');
        $i++;
    }
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels . '</Relationships>');
    $zip->close();

    return $path;
}

const TEAM   = 1;
const TENANT = 1;

DB::table('asset_tenants')->insert(['id' => TENANT, 'team_id' => TEAM, 'name' => 'Test', 'is_default' => true]);
TenantContext::forceTenant(TENANT);

$h = fn (array $v) => DB::table('asset_holders')->insertGetId($v + ['team_id' => TEAM, 'tenant_id' => TENANT]);
$jemm   = $h(['user_principal_name' => 'c.jemm@firma.com', 'display_name' => 'CAROLIN JEMM']);
$raters = $h(['user_principal_name' => 'a.raters@firma.com', 'display_name' => 'ANDREA RATERS']);

// Lap+Dock kommt (wie auf demo) aus den Geräten. seedBroichDefaults legt nur an (firstOrCreate) und
// dreht die Quelle nicht zurück.
$lapType = DB::table('asset_cost_types')->insertGetId([
    'team_id' => TEAM, 'tenant_id' => TENANT, 'key' => 'lap_dock', 'name' => 'Lap+Dock',
    'aggregation_source' => 'asset_device', 'frequency_default' => 'monthly',
]);
// Eine alte Import-Zeile dieser Kostenart (wie vor der Umstellung) — muss nach dem Lauf weg sein.
DB::table('asset_cost_lines')->insert([
    'team_id' => TEAM, 'tenant_id' => TENANT, 'cost_type_id' => $lapType, 'label' => 'Lap+Dock', 'amount' => 21.36,
    'frequency' => 'monthly', 'source' => 'excel_import', 'import_hash' => str_repeat('a', 40),
]);

$head = ['Anzeigename', 'Kostenstelle', 'MS Lizenz', 'MS Lizenz Preis', 'Vodafone Lizenzen', 'VF Lizenz Preis', 'VF Lizenz Rabatt',
    'Laptop Name', 'Lap+Dock Preis', 'Laptop Versicherung', 'O365 Backup Preis', 'Handy', 'Brevo', 'OptiSings', 'FirstInVision',
    'Adobe InDesign', 'MobileIron Basic Lizenz', 'MobileIron'];
$file = writeXlsx([
    'Übersicht' => [
        $head,
        ['ANDREA RATERS', 1590, 'Business Premium', 15.15, '', 0, 0, 'KB-LNVE16-X', 64.08, 0, 3.35, 0, 0, 0, 0, 0, 0, 0],
    ],
    'Claude' => [
        ['Mitarbeiter', 'E-Mail-Adresse', 'Kostenstelle', 'Kosten in Euro', '', 'Preis pro Lizenz/Monat (netto)'],
        ['CAROLIN JEMM', 'c.jemm@firma.com', 1900, 32.5, '', 32.5],
        ['OHNE KOSTEN', 'x@firma.com', 1900, 0],
    ],
    // Wie die echte Datei (Stand 2026-12): unter der Tabelle SUMME + Preis-Legende.
    'BPEvent' => [
        ['Kostenstellen', 'Voll 128 €', 'Voll 25 €', 'Voll 27,50 €', 'Passiv', 'Betrieb', 'Kosten', '', 'gebucht', 'Diff', 'Gegenkonto', 'Konto', 'S/H'],
        [1500, 0, 4, 0, 0, 0, 116, '', 116, 0, '6495 00', '1900 03'],
        ['FCC', 0, 0, 0, 0, 0, 0],
        ['SUMME', 1, 34, 4, 4, 3, 1432, '', 1846],
        ['', '', '', '', '', '', 0, 'Differenz'],
        ['Typ', 'Anzahl', 'Stück', 'Gesamt', '', '', 2025, 'Anzahl', 'Stück'],
        ['Voll', 1, 150, 150, '', '', '', 1, 128],
    ],
]);

$service = app(CostExcelImportService::class);

// --- Probelauf ---------------------------------------------------------------------------------
$dry = $service->import(TEAM, $file, 'test', true, TENANT);
check('Probelauf: Claude-Positionen gezählt', 1, $dry['claude'] ?? null);
check('Probelauf: nichts geschrieben (nur die alte Zeile)', 1, DB::table('asset_cost_lines')->count());
check('Probelauf: Kostenart claude nicht dauerhaft angelegt', 0, DB::table('asset_cost_types')->where('key', 'claude')->count());
check('Statistik nur skalare Werte', true, collect($dry)->every(fn ($v) => is_scalar($v)));

// --- Echter Lauf -------------------------------------------------------------------------------
$res = $service->import(TEAM, $file, 'test', false, TENANT);

$claudeType = DB::table('asset_cost_types')->where('key', 'claude')->first();
check('Kostenart claude angelegt', true, $claudeType !== null);
check('claude: Quelle cost_line, Bezug Person', ['cost_line', 'person'], [$claudeType->aggregation_source ?? null, $claudeType->allocation_level ?? null]);
check('claude: Kreditor BHG.DIGITAL', 'BHG.DIGITAL', DB::table('asset_vendors')->where('id', $claudeType->vendor_default_id ?? 0)->value('name'));

$claude = DB::table('asset_cost_lines')->where('cost_type_id', $claudeType->id ?? 0)->whereNull('deleted_at')->get();
check('genau eine Claude-Position (0-€-Zeile übersprungen)', 1, $claude->count());
check('Claude-Position am Träger', $jemm, (int) ($claude->first()->assignee_id ?? 0));
check('Claude-Position Betrag', '32.50', number_format((float) ($claude->first()->amount ?? 0), 2, '.', ''));
check('Claude-Position KST 1900', '1900', DB::table('asset_cost_centers')->where('id', $claude->first()->cost_center_id ?? 0)->value('code'));

check('Lap+Dock: keine Kostenposition (Wert aus den Geräten)', 0,
    DB::table('asset_cost_lines')->where('cost_type_id', $lapType)->count());
check('Statistik meldet den Skip', 'Lap+Dock: 1', $res['übersprungen (Wert aus anderer Quelle)'] ?? null);

$o365 = DB::table('asset_cost_lines')->join('asset_cost_types', 'asset_cost_types.id', '=', 'asset_cost_lines.cost_type_id')
    ->where('asset_cost_types.key', 'o365_backup')->select('asset_cost_lines.*')->first();
check('O365-Backup weiterhin importiert, am Träger', $raters, (int) ($o365->assignee_id ?? 0));

$kst1590 = DB::table('asset_cost_centers')->where('code', '1590')->first();
check('KST 1590 angelegt', true, $kst1590 !== null);
check('KST 1590 unter verwaltung', 'verwaltung', DB::table('asset_cost_centers')->where('id', $kst1590->parent_id ?? 0)->value('code'));

$bp = DB::table('asset_cost_lines')->join('asset_cost_types', 'asset_cost_types.id', '=', 'asset_cost_lines.cost_type_id')
    ->where('asset_cost_types.key', 'bpevent')->where('asset_cost_lines.team_id', TEAM)->select('asset_cost_lines.*')->get();
check('BPEvent: nur die echte KST-Zeile (SUMME/Legende ignoriert)', [116.0], $bp->map(fn ($l) => (float) $l->amount)->all());
check('BPEvent: keine erfundenen Kostenstellen', 0, DB::table('asset_cost_centers')->whereIn('code', ['SUMME', 'Typ', 'Voll'])->count());

// --- Idempotenz --------------------------------------------------------------------------------
$before = DB::table('asset_cost_lines')->whereNull('deleted_at')->count();
$service->import(TEAM, $file, 'test', false, TENANT);
check('zweiter Lauf: gleiche Zeilenzahl', $before, DB::table('asset_cost_lines')->whereNull('deleted_at')->count());

// --- Team ohne Gerätekosten (wie office): Lap+Dock als Position, Spalte I ist Quartalsbetrag ------
const TEAM2   = 2;
const TENANT2 = 2;
DB::table('asset_tenants')->insert(['id' => TENANT2, 'team_id' => TEAM2, 'name' => 'Test 2', 'is_default' => true]);
DB::table('asset_holders')->insert(['team_id' => TEAM2, 'tenant_id' => TENANT2, 'user_principal_name' => 'a.raters@firma.com', 'display_name' => 'ANDREA RATERS']);
TenantContext::forceTenant(TENANT2);
$service->import(TEAM2, $file, 'test', false, TENANT2);
$lap2 = DB::table('asset_cost_lines')->join('asset_cost_types', 'asset_cost_types.id', '=', 'asset_cost_lines.cost_type_id')
    ->where('asset_cost_types.key', 'lap_dock')->where('asset_cost_lines.team_id', TEAM2)->select('asset_cost_lines.*')->get();
check('Team 2: eine Lap+Dock-Position', 1, $lap2->count());
check('Team 2: Lap+Dock 64,08 quartalsweise (= 21,36 €/Monat)', ['64.08', 'quarterly'],
    [number_format((float) ($lap2->first()->amount ?? 0), 2, '.', ''), $lap2->first()->frequency ?? null]);
$o365b = DB::table('asset_cost_lines')->join('asset_cost_types', 'asset_cost_types.id', '=', 'asset_cost_lines.cost_type_id')
    ->where('asset_cost_types.key', 'o365_backup')->where('asset_cost_lines.team_id', TEAM2)->value('asset_cost_lines.frequency');
check('Team 2: übrige Übersicht-Spalten bleiben monatlich', 'monthly', $o365b);

check_summary();
