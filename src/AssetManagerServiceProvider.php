<?php

namespace Platform\AssetManager;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Platform\AssetManager\Models\AssetDevice;
use Platform\AssetManager\Models\AssetItem;
use Platform\AssetManager\Policies\AssetDevicePolicy;
use Platform\AssetManager\Policies\AssetItemPolicy;
use Platform\Core\PlatformCore;
use Platform\Core\Routing\ModuleRouter;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class AssetManagerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/asset-manager.php', 'asset-manager');

        // Weg zum Rechnungssystem (docs/adr/0021). Als Binding und nicht als direkte Instanziierung,
        // damit die lokalen Prüfskripte und Tests einen Doppelgänger einsetzen können, ohne dass ein
        // Beleg in einem fremden System entsteht.
        $this->app->bind(
            \Platform\AssetManager\Services\BillingGateway::class,
            \Platform\AssetManager\Services\EasybillBillingGateway::class,
        );

        // Lesender Abgleich der gestellten Belege (#1107) — eigene Naht, ohne Schreibweg.
        $this->app->bind(
            \Platform\AssetManager\Services\BillingDocumentSource::class,
            \Platform\AssetManager\Services\EasybillBillingGateway::class,
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                \Platform\AssetManager\Console\Commands\SyncIntuneDevicesCommand::class,
                \Platform\AssetManager\Console\Commands\SyncLicensesCommand::class,
                \Platform\AssetManager\Console\Commands\ImportTenantUsersCommand::class,
                \Platform\AssetManager\Console\Commands\BackfillHoldersCommand::class,
                \Platform\AssetManager\Console\Commands\ClassifyHoldersCommand::class,
                \Platform\AssetManager\Console\Commands\MergeDeletedHoldersCommand::class,
                \Platform\AssetManager\Console\Commands\ImportCostExcelCommand::class,
            ]);
        }
    }

    public function boot(): void
    {
        if (
            config()->has('asset-manager.routing') &&
            config()->has('asset-manager.navigation') &&
            PlatformCore::modulesTableExists()
        ) {
            PlatformCore::registerModule([
                'key'        => 'asset-manager',
                'title'      => 'Asset Manager',
                'group'      => 'tools',
                'routing'    => config('asset-manager.routing'),
                'guard'      => config('asset-manager.guard'),
                'navigation' => config('asset-manager.navigation'),
                'sidebar'    => config('asset-manager.sidebar'),
            ]);
        }

        if (PlatformCore::getModule('asset-manager')) {
            ModuleRouter::group('asset-manager', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
            });

            ModuleRouter::apiGroup('asset-manager', function () {
                $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
            });
        }

        Gate::policy(AssetDevice::class, AssetDevicePolicy::class);
        Gate::policy(AssetItem::class, AssetItemPolicy::class);

        // Zentrale Schreibrechte-Ability (ADR 0004): jeder mutierende Pfad — UI UND MCP — verlangt
        // einheitlich Owner/Admin des aktuellen Teams. Eine Wahrheitsquelle (TeamRole::isOwnerOrAdmin),
        // die UI (Gate::authorize / canManage) und Tools (Gate::forUser($context->user)->allows(...))
        // teilen, damit die Berechtigungsgrenze nicht vom Kanal abhängt.
        // Optionales Team-Argument (#943): MCP-Tools prüfen gegen das Team ihres Kontexts, nicht gegen
        // das currentTeam des Users — `Gate::forUser($u)->allows('asset-manager.manage', [$teamId])`.
        Gate::define('asset-manager.manage', fn ($user, ?int $teamId = null) => $teamId !== null
            ? \Platform\AssetManager\Support\TeamRole::isOwnerOrAdminOf($user, $teamId)
            : \Platform\AssetManager\Support\TeamRole::isOwnerOrAdmin($user));

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->publishes([
            __DIR__.'/../config/asset-manager.php' => config_path('asset-manager.php'),
        ], 'config');

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'asset-manager');

        // Modul-lokaler Actionbar-Adapter (siehe resources/views/components/page-actionbar.blade.php):
        // reicht unseren benannten actions-Slot in den Default-Slot des UI-x-ui-page-actionbar durch.
        Blade::component('asset-manager::components.page-actionbar', 'asset-manager-page-actionbar');

        // Modul-lokales Status-/Kategorie-Badge (WCAG-AA, Farbfamilien-Pass-through, siehe ADR 0011).
        Blade::component('asset-manager::components.badge', 'asset-manager-badge');

        // Modul-lokale Design-System-Schicht (flach/clean, Navy-Primary, siehe ADR 0013 + DESIGN.md).
        // Token-Injektion (--am-*) + wiederverwendbare UI-Bausteine. UI-/Core-Modul bleiben unberührt.
        Blade::component('asset-manager::components.theme', 'asset-manager-theme');
        Blade::component('asset-manager::components.button', 'asset-manager-button');
        Blade::component('asset-manager::components.panel', 'asset-manager-panel');
        Blade::component('asset-manager::components.stat-card', 'asset-manager-stat-card');
        Blade::component('asset-manager::components.input', 'asset-manager-input');
        Blade::component('asset-manager::components.select', 'asset-manager-select');
        Blade::component('asset-manager::components.textarea', 'asset-manager-textarea');
        Blade::component('asset-manager::components.filter-section', 'asset-manager-filter-section');
        Blade::component('asset-manager::components.nav-item', 'asset-manager-nav-item');
        Blade::component('asset-manager::components.detail-list', 'asset-manager-detail-list');
        Blade::component('asset-manager::components.detail-row', 'asset-manager-detail-row');
        Blade::component('asset-manager::components.tabs', 'asset-manager-tabs');

        // Hinweis in Auswertungs-Sichten, wenn „Alle Tenants" aktiv ist (docs/adr/0016) — sonst ist
        // einer Kostenzahl nicht anzusehen, ob sie einen Kunden oder alle zusammen meint.
        Blade::component('asset-manager::components.all-tenants-notice', 'asset-manager-all-tenants-notice');

        $this->registerLivewireComponents();

        $this->registerTools();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('asset-manager:sync-intune')->hourly();

            // Verzeichnis-Abgleich der Asset-Träger — MUSS vor dem Lizenz-Sync laufen.
            //
            // Er ist der einzige Pfad, der `accountEnabled` übernimmt und ausgeschiedene Träger
            // stilllegt (docs/adr/0023). Ohne Zeitplan hing das an einem Klick, während die
            // Zählregel der Weiterberechnung nur aktive Träger sieht — der Kunde zahlte weiter für
            // Ausgeschiedene, sichtbar erst als falscher Betrag auf seiner Rechnung.
            //
            // 01:30 statt stündlich: der Lauf iteriert `/users` vollständig, und ein Austritt
            // braucht keine Minutenaktualität. Der Abstand zum Lizenz-Sync (02:00) ist bewusst —
            // der arbeitet danach auf einem Bestand, dessen Ausgeschiedene schon stillgelegt sind.
            $schedule->command('asset-manager:import-users')->dailyAt('01:30');

            $schedule->command('asset-manager:sync-licenses')->dailyAt('02:00');
        });
    }

    /**
     * Registriert die MCP/LLM-Tools des Moduls beim zentralen ToolRegistry.
     *
     * Explizite Registrierung (keine Auto-Discovery) — analog Planner. In try/catch, damit ein
     * fehlendes ToolRegistry (z. B. im Setup/Console-Boot) das Modul nicht lahmlegt.
     */
    protected function registerTools(): void
    {
        try {
            $registry = resolve(\Platform\Core\Tools\ToolRegistry::class);

            // Anker
            $registry->register(new \Platform\AssetManager\Tools\OverviewTool());

            // Asset-Träger
            $registry->register(new \Platform\AssetManager\Tools\Holders\ListHoldersTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\GetHolderTool());
            // Träger von Hand anlegen (#881) — Manuell-Tenant ohne Verzeichnis.
            $registry->register(new \Platform\AssetManager\Tools\Holders\CreateHolderTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\UpdateHolderTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\BulkAssignCostCenterTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\BulkSetHolderTypeTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\BulkSetBillingExclusionTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\MergeDeletedHoldersTool());
            // Klassifizierung exportieren/abgleichen (Typ, System, Ausnahme, Kostenstelle) — demo → office.
            $registry->register(new \Platform\AssetManager\Tools\Holders\ExportHolderClassificationTool());
            $registry->register(new \Platform\AssetManager\Tools\Holders\ApplyHolderClassificationTool());

            // Alte `…employees…`-Namen als Alias (ADR 0017): Tool-Namen sind über den Live-Connector
            // nach außen sichtbar. Ohne Alias bräche ein bestehender LLM-Aufruf mit „unbekanntes Tool"
            // — also ohne Hinweis, wo die Fähigkeit jetzt lebt. Die Aliase delegieren an die neuen
            // Tools und tragen `deprecated`/`use_instead` in der Antwort. Entfernen, sobald der
            // Connector eine Weile keine Aufrufe mehr darauf zeigt.
            $registry->register(new \Platform\AssetManager\Tools\Holders\Legacy\ListEmployeesAlias());
            $registry->register(new \Platform\AssetManager\Tools\Holders\Legacy\GetEmployeeAlias());
            $registry->register(new \Platform\AssetManager\Tools\Holders\Legacy\UpdateEmployeeAlias());
            $registry->register(new \Platform\AssetManager\Tools\Holders\Legacy\BulkAssignCostCenterAlias());

            // Geräte + Modelle
            $registry->register(new \Platform\AssetManager\Tools\Devices\ListDevicesTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\GetDeviceTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\UpdateDeviceTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\BulkUpdateDeviceCostTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\ListDeviceModelsTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\UpsertDeviceModelTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\DeviceStatusOverviewTool());
            $registry->register(new \Platform\AssetManager\Tools\Devices\ListDeviceEventsTool());

            // Geräteausgaben
            $registry->register(new \Platform\AssetManager\Tools\Handovers\ListHandoversTool());

            // Inventar (ADR 0012): manuelle Assets + Geräte in einer Liste, manuelle Assets lesen/anlegen/ändern.
            $registry->register(new \Platform\AssetManager\Tools\Inventory\ListInventoryTool());
            $registry->register(new \Platform\AssetManager\Tools\Inventory\GetItemTool());
            $registry->register(new \Platform\AssetManager\Tools\Inventory\CreateItemTool());
            $registry->register(new \Platform\AssetManager\Tools\Inventory\UpdateItemTool());

            // Weiterberechnung + DATEV (read-only)
            $registry->register(new \Platform\AssetManager\Tools\Billing\BillingPreviewTool());
            $registry->register(new \Platform\AssetManager\Tools\Billing\BillingRunsTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\DatevStatusTool());
            $registry->register(new \Platform\AssetManager\Tools\AlertsTool());

            // Lizenzen
            $registry->register(new \Platform\AssetManager\Tools\Licenses\ListLicensesTool());
            $registry->register(new \Platform\AssetManager\Tools\Licenses\ListUserLicensesTool());

            // Kosten-Auswertungen (read-only)
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostSummaryTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostByDimensionTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\TopEmployeesByCostTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostAllocationTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostAnomaliesTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostPlausibilityTool());
            $registry->register(new \Platform\AssetManager\Tools\Costs\CostReallocationTool());

            // Kostenpositionen
            $registry->register(new \Platform\AssetManager\Tools\CostLines\ListCostLinesTool());
            $registry->register(new \Platform\AssetManager\Tools\CostLines\CostLineHistoryTool());
            $registry->register(new \Platform\AssetManager\Tools\CostLines\CreateCostLineTool());
            $registry->register(new \Platform\AssetManager\Tools\CostLines\UpdateCostLineTool());
            $registry->register(new \Platform\AssetManager\Tools\CostLines\DeleteCostLineTool());
            $registry->register(new \Platform\AssetManager\Tools\CostLines\BulkReassignCostLineCenterTool());

            // Stammdaten
            $registry->register(new \Platform\AssetManager\Tools\MasterData\ListCostCentersTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\CreateCostCenterTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\DeleteCostCenterTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\ListCompaniesTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\ListCostTypesTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\UpdateCostTypeTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\DeleteCostTypeTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\ListVendorsTool());
            $registry->register(new \Platform\AssetManager\Tools\MasterData\DeleteVendorTool());

            // Sync
            $registry->register(new \Platform\AssetManager\Tools\Sync\SyncStatusTool());
            $registry->register(new \Platform\AssetManager\Tools\Sync\TriggerSyncTool());
            $registry->register(new \Platform\AssetManager\Tools\Sync\ListImportRunsTool());
        } catch (\Throwable $e) {
            \Log::warning('AssetManager: Tool-Registrierung fehlgeschlagen', ['error' => $e->getMessage()]);
        }
    }

    protected function registerLivewireComponents(): void
    {
        $basePath      = __DIR__ . '/Livewire';
        $baseNamespace = 'Platform\\AssetManager\\Livewire';
        $prefix        = 'asset-manager';

        if (!is_dir($basePath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relativePath = str_replace($basePath . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $classPath    = str_replace(['/', '.php'], ['\\', ''], $relativePath);
            $class        = $baseNamespace . '\\' . $classPath;

            if (!class_exists($class)) {
                continue;
            }

            // Jedes Pfad-Segment EINZELN kebaben, dann mit '.' joinen — sonst kebabt Str::kebab über die
            // Trenner hinweg und erzeugt einen führenden Bindestrich (z. B. "costs.-allocation" statt
            // "costs.allocation"), was bei verschachtelter Nutzung als 500-Falle endet.
            $aliasPath = collect(preg_split('#[\\\\/]#', str_replace('.php', '', $relativePath)))
                ->map(fn ($segment) => Str::kebab($segment))
                ->implode('.');
            $alias     = $prefix . '.' . $aliasPath;

            Livewire::component($alias, $class);
        }
    }
}
