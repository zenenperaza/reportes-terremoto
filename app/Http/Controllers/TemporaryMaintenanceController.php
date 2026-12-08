<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class TemporaryMaintenanceController extends Controller
{
    public function __invoke(): Response
    {
        $token = $this->maintenanceToken();

        abort_if($token === '', 503, 'Falta configurar SERVER_MAINTENANCE_TOKEN en el archivo .env.');
        abort_unless(hash_equals($token, (string) request('token')), 403);

        abort_if(request()->has('nly'), 422, 'El parámetro correcto es only. Corrija la dirección antes de ejecutar el mantenimiento.');

        abort_unless(in_array(request('only'), [null, '', 'cache', 'excel', 'permisos-beneficiarios', 'edicion-cruzada-grupos', 'periodos', 'indicadores-asociados', 'informes-servicios', 'mantenimiento-en-vivo', 'notificaciones', 'actualizacion-sia', 'actualizacion-informes', 'lugares-proyecto', 'actualizacion-buzon', 'indicadores-resumen', 'nacionalidad-beneficiarios', 'actualizacion-beneficiarios', 'actualizacion-buzon-registros', 'actualizacion-buzon-listados', 'actualizacion-buzon-publico', 'fecha-nacimiento-beneficiarios', 'actualizacion-buzon-registros-excel', 'codigos-resumen-por-proyecto', 'buzon-grupo-edad', 'exclusion-indicador-por-proyecto', 'correccion-paginacion-listados', 'excel-beneficiarios-listado', 'usuarios-conectados', 'buzon-exportacion-completa', 'excel-completo-coordinadores', 'excel-coordinadores-coordenadas'], true),
            422, 'Modo de mantenimiento no reconocido.');
        $permissionsOnly = request('only') === 'permisos-beneficiarios';
        $groupEditingOnly = request('only') === 'edicion-cruzada-grupos';
        $periodsOnly = request('only') === 'periodos';
        $associatedIndicatorsOnly = request('only') === 'indicadores-asociados';
        $serviceReportsOnly = request('only') === 'informes-servicios';
        $liveMaintenanceOnly = request('only') === 'mantenimiento-en-vivo';
        $notificationsOnly = request('only') === 'notificaciones';
        $siaUpdateOnly = request('only') === 'actualizacion-sia';
        $reportUpdateOnly = request('only') === 'actualizacion-informes';
        $projectPlacesOnly = request('only') === 'lugares-proyecto';
        $buzonUpdateOnly = request('only') === 'actualizacion-buzon';
        $summaryIndicatorsOnly = request('only') === 'indicadores-resumen';
        $nationalityOnly = request('only') === 'nacionalidad-beneficiarios';
        $beneficiaryUpdateOnly = request('only') === 'actualizacion-beneficiarios';
        $birthDateOnly = request('only') === 'fecha-nacimiento-beneficiarios';
        $buzonRecordsOnly = request('only') === 'actualizacion-buzon-registros';
        $buzonListsOnly = request('only') === 'actualizacion-buzon-listados';
        $buzonPublicOnly = request('only') === 'actualizacion-buzon-publico';
        $buzonRecordsExcelOnly = request('only') === 'actualizacion-buzon-registros-excel';
        $summaryProjectCodesOnly = request('only') === 'codigos-resumen-por-proyecto';
        $buzonAgeGroupOnly = request('only') === 'buzon-grupo-edad';
        $projectIndicatorExclusionOnly = request('only') === 'exclusion-indicador-por-proyecto';
        $periodPaginationOnly = request('only') === 'correccion-paginacion-listados';
        $listNumberExcelOnly = request('only') === 'excel-beneficiarios-listado';
        $connectedUsersOnly = request('only') === 'usuarios-conectados';
        $buzonFullExportOnly = request('only') === 'buzon-exportacion-completa';
        $coordinatorExcelCoordinatesOnly = request('only') === 'excel-coordinadores-coordenadas';
        $coordinatorExcelOnly = request('only') === 'excel-completo-coordinadores' || $coordinatorExcelCoordinatesOnly;
        $coordinatorExcelMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_12_03_120000_enable_coordinator_excel_exports.php', '--force' => true,
        ]];
        abort_if($coordinatorExcelOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo '.request('only').' no se puede combinar con otras opciones.');
        if ($coordinatorExcelCoordinatesOnly) {
            foreach (array_keys($this->laGuairaCoordinatesMarkers()) as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            foreach ($this->laGuairaCoordinatesMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'Suba '.$file.' actualizado: falta la validación compartida de coordenadas La Guaira/Vargas. No se ejecutaron comandos.');
            }
            abort_unless($this->laGuairaCoordinatesRuntimeAvailable(), 422,
                'No se confirmó la equivalencia La Guaira/Vargas manteniendo la validación de municipio y país. No se ejecutaron comandos.');
        }
        if ($coordinatorExcelOnly) {
            foreach ($this->coordinatorExcelFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            foreach ($this->coordinatorExcelMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'Suba '.$file.' actualizado: falta la exportación completa para coordinadores. No se ejecutaron comandos.');
            }
            abort_unless(method_exists(\App\Models\User::class, 'canExportBeneficiaryPersonalData')
                && \Illuminate\Support\Facades\Schema::hasColumns('beneficiaries', ['birth_date', 'national_id', 'full_name', 'report_id'])
                && defined(\App\Services\BuzonDataTable::class.'::EXCEL_COLUMNS'), 422,
                'Este modo presupone los reportes, birth_date y el Excel completo del Buzón ya instalados. No se ejecutaron comandos.');
        }
        $buzonCoordinatorExportMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_12_02_120000_grant_buzon_export_to_coordinators.php', '--force' => true,
        ]];
        abort_if($buzonFullExportOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo buzon-exportacion-completa no se puede combinar con otras opciones.');
        if ($buzonFullExportOnly) {
            foreach ($this->buzonFullExportFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            foreach ($this->buzonFullExportMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'Suba '.$file.' actualizado: falta la exportación completa del Buzón. No se ejecutaron comandos.');
            }
            abort_unless(defined(\App\Services\BuzonDataTable::class.'::EXCEL_COLUMNS')
                && \Illuminate\Support\Facades\Schema::hasColumns('buzon_entries', ['phone', 'age', 'age_group', 'gender', 'disabilities', 'afro_descendant', 'comment', 'improvement'])
                && \Spatie\Permission\Models\Permission::where('guard_name', 'web')->where('name', 'exportar buzon')->exists(), 422,
                'Este modo requiere el Buzón actualizado, sus campos y el permiso exportar buzon ya instalados. No se ejecutaron comandos.');
        }
        abort_if($connectedUsersOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo usuarios-conectados no se puede combinar con otras opciones.');
        if ($connectedUsersOnly) {
            foreach ($this->connectedUsersFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            foreach ($this->connectedUsersMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'Suba '.$file.' actualizado: falta sincronizar la lista de usuarios conectados. No se ejecutaron comandos.');
            }
            abort_unless($this->connectedUsersRuntimeAvailable(), 422,
                'Este modo requiere UserPresence actualizado y la estructura de presencia ya instalada. No se ejecutaron comandos ni migraciones.');
        }
        abort_if($listNumberExcelOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo excel-beneficiarios-listado no se puede combinar con otras opciones.');
        abort_if($periodPaginationOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo correccion-paginacion-listados no se puede combinar con otras opciones.');
        if ($periodPaginationOnly || $listNumberExcelOnly) {
            foreach ($listNumberExcelOnly ? $this->listNumberExcelFiles() : $this->periodPaginationFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless($this->deploymentFileContains('app/Http/Controllers/ReportController.php',
                "->appends(['reporting_period' => ReportPeriod::selection("), 422,
                'Suba ReportController actualizado: falta normalizar los períodos en los enlaces de paginación.');
            abort_unless($this->periodPaginationRuntimeAvailable(), 422,
                'Suba app/Support/ReportPeriod.php actualizado: falta la validación de períodos con índices numéricos discontinuos.');
        }
        if ($listNumberExcelOnly) {
            foreach ($this->listNumberExcelMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'Suba '.$file.' actualizado: falta la columna Número de listado y su vínculo con el listado original.');
            }
            abort_unless($this->listNumberExcelRuntimeAvailable(), 422,
                'Este modo requiere PhpSpreadsheet y la estructura de beneficiarios con report_id y birth_date ya instalada. No se ejecutaron comandos.');
        }
        abort_if($projectIndicatorExclusionOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo exclusion-indicador-por-proyecto no se puede combinar con otras opciones.');
        abort_if($buzonAgeGroupOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo buzon-grupo-edad no se puede combinar con otras opciones.');
        abort_if($summaryProjectCodesOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo codigos-resumen-por-proyecto no se puede combinar con opciones de caché o importación.');
        abort_if($buzonRecordsExcelOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-buzon-registros-excel no se puede combinar con opciones de caché o importación.');
        abort_if($buzonPublicOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-buzon-publico no se puede combinar con opciones de caché o importación.');
        abort_if($buzonListsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-buzon-listados no se puede combinar con opciones de caché o importación.');
        abort_if($buzonRecordsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-buzon-registros no se puede combinar con opciones de caché o importación.');
        abort_if($birthDateOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo fecha-nacimiento-beneficiarios no se puede combinar con otras opciones.');
        abort_if($beneficiaryUpdateOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-beneficiarios no se puede combinar con opciones de caché o importación.');
        abort_if($nationalityOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo nacionalidad-beneficiarios no se puede combinar con opciones de caché o importación.');
        abort_if($summaryIndicatorsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo indicadores-resumen no se puede combinar con opciones de caché o importación.');
        abort_if($buzonUpdateOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-buzon no se puede combinar con opciones de caché o importación.');
        abort_if($projectPlacesOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo lugares-proyecto no se puede combinar con opciones de caché o importación.');
        abort_if($reportUpdateOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-informes no se puede combinar con opciones de caché o importación.');
        abort_if($siaUpdateOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo actualizacion-sia no se puede combinar con opciones de caché o importación.');
        abort_if($notificationsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo notificaciones no se puede combinar con opciones de caché o importación.');
        abort_if($liveMaintenanceOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo mantenimiento-en-vivo no se puede combinar con opciones de caché o importación.');
        abort_if($serviceReportsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo informes-servicios no se puede combinar con opciones de caché o importación.');
        abort_if($associatedIndicatorsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo indicadores-asociados no se puede combinar con opciones de caché o importación.');
        abort_if($periodsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo periodos no se puede combinar con opciones de caché o importación.');
        abort_if($permissionsOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo permisos-beneficiarios no se puede combinar con opciones de caché o importación.');
        abort_if($groupEditingOnly && request()->hasAny(['only_cache', 'import_excel', 'apply', 'decisions']),
            422, 'El modo edicion-cruzada-grupos no se puede combinar con opciones de caché o importación.');

        $permissionMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_09_23_180000_add_beneficiary_management_permissions.php',
            '--force' => true,
        ]];
        abort_if($permissionsOnly && ! is_file(base_path($permissionMigration['parameters']['--path'])),
            422, 'Suba la migración 2026_09_23_180000_add_beneficiary_management_permissions.php antes de continuar.');

        $groupEditingMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_09_23_160539_add_allow_member_editing_to_user_groups_table.php',
            '--force' => true,
        ]];
        abort_if($groupEditingOnly && ! is_file(base_path($groupEditingMigration['parameters']['--path'])),
            422, 'Suba la migración 2026_09_23_160539_add_allow_member_editing_to_user_groups_table.php antes de continuar.');

        $periodMigrations = array_map(fn (string $path): array => [
            'name' => 'migrate', 'parameters' => ['--path' => $path, '--force' => true],
        ], [
            'database/migrations/2026_09_28_120000_add_reporting_period_to_reports.php',
            'database/migrations/2026_09_28_130000_create_reporting_periods_table.php',
        ]);
        if ($periodsOnly) {
            $requiredFiles = array_merge(array_column(array_column($periodMigrations, 'parameters'), '--path'), [
                'app/Models/ReportingPeriod.php',
                'app/Support/ReportPeriod.php',
                'app/Http/Middleware/ReportPeriodTransaction.php',
                'resources/views/reports/partials/period-filter.blade.php',
                'public/css/system-configuration.css',
                'public/js/navigation-disclosure.js',
                'public/js/period-filter.js',
            ]);
            foreach ($requiredFiles as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $associatedIndicatorMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_09_30_120000_create_associated_indicators_tables.php',
            '--force' => true,
        ]];
        if ($associatedIndicatorsOnly) {
            foreach ([
                $associatedIndicatorMigration['parameters']['--path'],
                'app/Models/IndicadorProyecto.php',
                'app/Http/Controllers/IndicadorProyectoController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Requests/Concerns/ValidatesAssociatedIndicators.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'resources/views/proyectos/indicadores/index.blade.php',
                'resources/views/proyectos/indicadores/asociados.blade.php',
                'resources/views/reports/create.blade.php',
                'public/js/associated-indicators.js',
                'public/css/indicator-select2.css',
                'routes/web.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $serviceReportMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_10_06_120000_add_service_report_permissions.php',
            '--force' => true,
        ]];
        if ($serviceReportsOnly) {
            foreach ([
                $serviceReportMigration['parameters']['--path'],
                'app/Http/Controllers/ServicioProgramadoController.php',
                'app/Services/ProgrammedServicesExcelExport.php',
                'app/Http/Controllers/PermissionController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Models/Report.php',
                'app/Models/ServicioActividad.php',
                'app/Support/ReportPeriodDates.php',
                'resources/views/servicios/programados.blade.php',
                'resources/views/servicios/partials/entregas.blade.php',
                'resources/views/servicios/index.blade.php',
                'resources/views/layouts/app.blade.php',
                'resources/views/reports/index.blade.php',
                'resources/views/reports/partials/period-filter.blade.php',
                'resources/views/reports/partials/period-date-assets.blade.php',
                'resources/views/reports/partials/period-date-error.blade.php',
                'public/css/programmed-services.css',
                'public/css/report-datatable.css',
                'public/js/service-report-table.js',
                'public/js/report-period-dates.js',
                'public/assets/libs/flatpickr/flatpickr.min.js',
                'public/assets/libs/flatpickr/flatpickr.min.css',
                'public/assets/libs/flatpickr/l10n/es.js',
                'public/js/period-filter.js',
                'public/vendor/datatables/dataTables.min.js',
                'public/vendor/datatables/dataTables.dataTables.min.css',
                'public/vendor/datatables/dataTables.responsive.min.js',
                'public/vendor/datatables/responsive.dataTables.min.css',
                'routes/web.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 422,
                'Falta PhpSpreadsheet. Instale las dependencias de Composer del proyecto antes de continuar.');
        }

        $presenceMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_10_08_120000_create_user_presences_table.php', '--force' => true,
        ]];
        $notificationMigrations = array_map(fn ($path) => ['name' => 'migrate', 'parameters' => ['--path' => $path, '--force' => true]], [
            'database/migrations/2026_10_09_120000_create_system_notifications_table.php',
            'database/migrations/2026_10_09_120100_add_receive_notifications_permission.php',
        ]);
        if ($notificationsOnly || $siaUpdateOnly) {
            foreach (array_merge(array_column(array_column($notificationMigrations, 'parameters'), '--path'), [
                'app/Models/SystemNotification.php', 'app/Support/SystemNotifications.php', 'app/Models/User.php',
                'app/Http/Controllers/AuthController.php', 'app/Http/Controllers/ReportController.php',
                'app/Http/Controllers/SystemMaintenanceController.php', 'app/Http/Controllers/PermissionController.php',
                'resources/views/layouts/app.blade.php', 'resources/views/layouts/partials/desktop-notifications.blade.php',
                'public/js/desktop-notifications.js', 'public/js/system-live-maintenance.js', 'routes/web.php',
                'public/js/pwa.js', 'public/service-worker.js',
            ]) as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }
        if ($liveMaintenanceOnly || $siaUpdateOnly) {
            foreach ([
                $presenceMigration['parameters']['--path'],
                'app/Models/UserPresence.php', 'app/Models/SystemSetting.php',
                'app/Models/User.php', 'app/Models/SystemNotification.php', 'app/Support/SystemNotifications.php',
                'app/Http/Controllers/SystemMaintenanceController.php', 'app/Http/Controllers/AuthController.php',
                'resources/views/maintenance/index.blade.php', 'resources/views/maintenance/live-notice.blade.php',
                'resources/views/layouts/app.blade.php', 'public/css/system-maintenance.css',
                'resources/views/layouts/partials/desktop-notifications.blade.php', 'public/js/desktop-notifications.js',
                'public/css/maintenance-banner.css', 'public/js/system-live-maintenance.js', 'routes/web.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }
        if ($siaUpdateOnly) {
            // Complete the preflight before clearing caches or running migrations.
            // These are the other runtime files in the pending SIA deployment.
            foreach ([
                'app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php',
                'resources/views/layouts/partials/configuration-menu.blade.php',
                'resources/views/reports/create.blade.php', 'resources/views/reports/show.blade.php',
                'resources/views/beneficiaries/summary.blade.php', 'public/js/report-export.js',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        if ($reportUpdateOnly) {
            foreach ([
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BeneficiaryReportController.php',
                'app/Http/Controllers/DashboardController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Services/ReportSummaryExcelExport.php',
                'app/Services/ProgrammedServicesExcelExport.php',
                'app/Support/ReportPeriod.php', 'app/Support/ReportPeriodDates.php',
                'app/Support/SummaryIndicatorFilter.php', 'app/Services/ReportLocationOptions.php',
                'public/css/beneficiary-summary.css',
                'public/js/beneficiary-project-filter.js', 'public/js/beneficiary-indicator-picker.js',
                'public/js/report-period-dates.js', 'public/js/period-filter.js',
                'public/js/summary-indicator-filter.js',
                'public/css/report-excel-button.css', 'public/css/programmed-services.css',
                'public/js/general-report-locations.js', 'public/js/service-report-table.js',
                'resources/views/dashboard.blade.php',
                'resources/views/general-reports/index.blade.php',
                'resources/views/general-reports/partials/excel-export.blade.php',
                'resources/views/general-reports/partials/filters-and-summary.blade.php',
                'resources/views/indicator-reports/index.blade.php',
                'resources/views/beneficiaries/summary.blade.php',
                'resources/views/beneficiaries/partials/indicator-picker.blade.php',
                'resources/views/reports/partials/period-filter.blade.php',
                'resources/views/reports/partials/period-date-assets.blade.php',
                'resources/views/reports/partials/period-date-error.blade.php',
                'resources/views/reports/partials/summary-indicator-filter.blade.php',
                'resources/views/reports/create.blade.php',
                'resources/views/servicios/programados.blade.php',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 422,
                'Falta PhpSpreadsheet. Instale las dependencias de Composer del proyecto antes de continuar.');
        }

        $projectPlacesMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_10_22_120000_create_project_place_assignments_table.php',
            '--force' => true,
        ]];
        if ($projectPlacesOnly) {
            // Validate the complete upload before changing caches or the schema.
            foreach ([
                $projectPlacesMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/ProyectoController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Http/Requests/Concerns/ValidatesProjectPlaces.php',
                'app/Http/Requests/Concerns/PreservesReportLocation.php',
                'app/Models/Proyecto.php', 'app/Models/PlaceName.php',
                'resources/views/proyectos/create.blade.php',
                'resources/views/proyectos/edit.blade.php',
                'resources/views/proyectos/form.blade.php',
                'resources/views/proyectos/show.blade.php',
                'resources/views/reports/create.blade.php',
                'public/js/associated-indicators.js',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $buzonPublicMigrations = array_map(fn (string $path): array => [
            'name' => 'migrate', 'parameters' => ['--path' => $path, '--force' => true],
        ], [
            'database/migrations/2026_11_17_120000_add_public_source_to_buzon_entries.php',
            'database/migrations/2026_11_17_140000_add_logo_to_donantes.php',
            'database/migrations/2026_11_17_150000_add_public_submission_key_to_buzon_entries.php',
        ]);
        if ($buzonPublicOnly) {
            // Check the complete upload and previous installation before changing caches or schema.
            foreach (array_merge(array_column(array_column($buzonPublicMigrations, 'parameters'), '--path'), [
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BuzonController.php', 'app/Http/Controllers/PublicBuzonController.php',
                'app/Http/Controllers/DonanteController.php', 'app/Http/Controllers/DonorLogoController.php',
                'app/Http/Requests/SavePublicBuzonEntryRequest.php', 'app/Http/Requests/SaveBuzonEntryRequest.php',
                'app/Http/Middleware/PublicBuzonAccess.php', 'app/Http/Middleware/RecordAuditLog.php',
                'app/Models/BuzonEntry.php', 'app/Models/Donante.php', 'app/Models/Proyecto.php',
                'app/Models/User.php', 'app/Models/UserGroup.php',
                'app/Support/PublicBuzonLink.php', 'app/Support/DonorLogo.php',
                'app/Providers/AppServiceProvider.php', 'bootstrap/app.php',
                'resources/views/buzon/index.blade.php', 'resources/views/buzon/form.blade.php',
                'resources/views/buzon/public/index.blade.php', 'resources/views/buzon/partials/public-link.blade.php',
                'resources/views/buzon/partials/entries.blade.php', 'resources/views/buzon/partials/entry-actions.blade.php',
                'app/Services/BuzonDataTable.php', 'public/js/buzon-table.js',
                'resources/views/buzon/partials/feedback-type.blade.php',
                'resources/views/buzon/partials/demographic-radios.blade.php',
                'resources/views/buzon/public/form.blade.php', 'resources/views/buzon/public/unavailable.blade.php',
                'resources/views/buzon/public/thanks.blade.php',
                'resources/views/donantes/create.blade.php', 'resources/views/donantes/edit.blade.php',
                'resources/views/donantes/form.blade.php',
                'public/css/buzon.css', 'public/css/buzon-public.css', 'public/css/donor-logo.css',
                'public/css/buzon-feedback.css', 'public/js/buzon-feedback.js',
                'public/js/buzon-dictation.js', 'public/js/buzon-voice-data.js',
                'public/js/buzon-public-link.js', 'public/vendor/qrcodegen/qrcodegen.js',
                'public/js/buzon-public-submit.js',
                'public/js/buzon-share-project.js',
                'public/vendor/select2/js/jquery.min.js', 'public/vendor/select2/js/select2.full.min.js',
                'public/vendor/select2/css/select2.min.css',
                'public/vendor/qrcodegen/README.md', 'public/icons/asonacop-app.png',
                'public/assets/images/asonacop/logo.png',
                'routes/web.php', 'routes/maintenance.php',
            ]) as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless($this->groupAuthorScopesAvailable() && $this->buzonPublicRuntimeAvailable(), 422,
                'Suba los modelos, controladores y soportes actualizados del Buzón público y del logo de Donantes: faltan métodos requeridos.');
            abort_unless($this->buzonPublicPrerequisitesAvailable(), 422,
                'Este modo requiere el Buzón ya instalado con sus listados y cuatro permisos. Complete esas actualizaciones antes de continuar.');
            foreach ([
                'app/Http/Controllers/BuzonController.php' => ['DonorLogo::url', 'publicLinkProjects'],
                'app/Http/Controllers/PublicBuzonController.php' => ['submitted_via_public_link = true', 'public_submission_key', 'public_buzon_success', 'buzon.public.thanks'],
                'app/Http/Requests/SavePublicBuzonEntryRequest.php' => ['submission_token', 'public_submission_key', 'required_if:feedback_type,request'],
                'app/Http/Requests/SaveBuzonEntryRequest.php' => ['required_if:feedback_type,request'],
                'resources/views/buzon/form.blade.php' => ['buzon.partials.feedback-type', 'buzon.partials.demographic-radios', 'buzon-feedback.js'],
                'resources/views/buzon/partials/demographic-radios.blade.php' => ['type="radio"', 'data-buzon-demographic'],
                'resources/views/buzon/partials/feedback-type.blade.php' => ['type="radio"', 'data-buzon-contact'],
                'resources/views/buzon/public/form.blade.php' => ['submission_token', 'buzon-public-submit.js', 'buzon.partials.feedback-type', 'buzon.partials.demographic-radios', 'buzon-feedback.js'],
                'resources/views/buzon/public/thanks.blade.php' => ['Gracias por su opinión, fue registrada satisfactoriamente.', '5;url=https://asonacop.org/'],
                'app/Http/Controllers/DonanteController.php' => ['DonorLogo::store', 'remove_logo'],
                'app/Models/Donante.php' => ["protected \$hidden = ['logo_path']"],
                'app/Models/BuzonEntry.php' => ['public_recipient_id', 'submitted_via_public_link', 'Solicitud'],
                'app/Http/Middleware/PublicBuzonAccess.php' => ['hasValidSignature', 'maintenanceEnabled'],
                'app/Providers/AppServiceProvider.php' => ["RateLimiter::for('public-buzon-submit'"],
                'bootstrap/app.php' => ["routeIs('public-buzon.*')", 'buzon.public.unavailable', 'public_buzon_error'],
                'resources/views/buzon/index.blade.php' => ['buzon.partials.entries'],
                'resources/views/buzon/public/index.blade.php' => ['buzon.partials.public-link', 'buzon.partials.entries'],
                'resources/views/buzon/partials/public-link.blade.php' => ['data-asonacop-logo', 'data-project-logo', 'data-donor-name', 'data-public-donor-preview', 'buzon-share-project.js', 'buzon-public-link.js', 'qrcodegen.js'],
                'resources/views/buzon/partials/entries.blade.php' => ['Enlace externo', 'buzon-table.js', 'data-url'],
                'resources/views/donantes/create.blade.php' => ['multipart/form-data'],
                'resources/views/donantes/edit.blade.php' => ['multipart/form-data'],
                'resources/views/donantes/form.blade.php' => ['Logo del donante', 'remove_logo'],
                'routes/web.php' => ["prefix('buzon-publico')", 'PublicBuzonAccess::class', 'public-buzon-submit',
                    'RecordAuditLog::class', 'DonorLogoController::class', "name('donantes.logo')"],
            ] as $file => $markers) {
                foreach ($markers as $marker) {
                    abort_unless($this->deploymentFileContains($file, $marker), 422,
                        'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
                }
            }
        }

        $buzonListsMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_11_120000_create_buzon_lists.php', '--force' => true,
        ]];
        if ($buzonListsOnly) {
            foreach ([
                $buzonListsMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BuzonController.php', 'app/Http/Controllers/ProyectoController.php',
                'app/Http/Requests/SaveBuzonEntryRequest.php',
                'app/Models/BuzonList.php', 'app/Models/BuzonEntry.php', 'app/Models/Proyecto.php',
                'app/Models/User.php', 'app/Models/UserGroup.php',
                'app/Models/SystemSetting.php', 'app/Models/ReportingPeriod.php',
                'app/Providers/AppServiceProvider.php', 'app/Support/PeriodClosingNotice.php', 'app/Support/ReportPeriod.php',
                'app/Http/Middleware/PrivateBuzonResponse.php', 'app/Http/Middleware/RecordAuditLog.php',
                'resources/views/buzon/form.blade.php', 'resources/views/buzon/index.blade.php',
                'resources/views/buzon/lists/index.blade.php', 'resources/views/buzon/lists/show.blade.php',
                'resources/views/buzon/lists/partials/entries.blade.php', 'resources/views/buzon/partials/delete-button.blade.php',
                'app/Services/BuzonListsDataTable.php', 'resources/views/buzon/lists/partials/actions.blade.php',
                'public/js/buzon-lists-table.js', 'public/vendor/datatables/dataTables.min.js',
                'public/vendor/datatables/dataTables.responsive.min.js', 'public/vendor/datatables/dataTables.dataTables.min.css',
                'public/vendor/datatables/responsive.dataTables.min.css',
                'resources/views/layouts/app.blade.php', 'resources/views/layouts/partials/period-closing-notice.blade.php',
                'public/css/buzon.css', 'public/css/period-closing-notice.css',
                'public/js/buzon.js', 'public/js/buzon-dictation.js', 'public/js/buzon-voice-data.js',
                'public/js/period-closing-notice.js', 'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless($this->groupAuthorScopesAvailable(), 422,
                'Suba app/Models/User.php actualizado: el Buzón necesita los métodos públicos de autores visibles y editables del grupo.');
            abort_unless($this->buzonListsRuntimeAvailable(), 422,
                'Suba los modelos, el controlador del Buzón y PeriodClosingNotice actualizados: faltan métodos de listados o del aviso de cierre.');
            foreach ([
                'app/Providers/AppServiceProvider.php' => 'Event::listen(Login::class',
                'resources/views/layouts/app.blade.php' => 'layouts.partials.period-closing-notice',
                'resources/views/buzon/form.blade.php' => 'buzon.lists.partials.entries',
                'resources/views/buzon/index.blade.php' => 'buzon.lists',
                'app/Http/Requests/SaveBuzonEntryRequest.php' => 'BuzonList::appendableBy',
                'app/Http/Controllers/ProyectoController.php' => '->buzonLists()',
                'routes/web.php' => '/listados/{listing}',
            ] as $file => $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
            }
        }

        $buzonPermissionsMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_04_120000_add_buzon_action_permissions.php',
            '--force' => true,
        ]];
        if ($buzonRecordsOnly) {
            // Cover both pending features, including the new request, service
            // and Blade partial, before changing any cache or permission.
            foreach ([
                $buzonPermissionsMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BuzonController.php',
                'app/Http/Controllers/PermissionController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Controllers/BeneficiaryLookupController.php',
                'app/Http/Requests/ContinueReportBeneficiaryRequest.php',
                'app/Http/Requests/SaveBuzonEntryRequest.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/UpdateBeneficiaryRequest.php',
                'app/Http/Requests/Concerns/ValidatesBeneficiaryCaregiver.php',
                'app/Http/Requests/Concerns/PreservesReportLocation.php',
                'app/Http/Requests/Concerns/ValidatesAssociatedIndicators.php',
                'app/Http/Middleware/PrivateBuzonResponse.php',
                'app/Http/Middleware/RecordAuditLog.php',
                'app/Http/Middleware/ReportPeriodTransaction.php',
                'app/Models/BuzonEntry.php',
                'app/Models/User.php', 'app/Models/UserGroup.php',
                'app/Services/ReportContinuation.php',
                'app/Services/ReportDataTable.php',
                'app/Support/ReportPeriod.php', 'config/reports.php',
                'resources/views/buzon/form.blade.php',
                'resources/views/buzon/index.blade.php',
                'resources/views/buzon/partials/delete-button.blade.php',
                'resources/views/layouts/app.blade.php',
                'resources/views/proyectos/show.blade.php',
                'resources/views/reports/create.blade.php',
                'resources/views/reports/index.blade.php',
                'resources/views/reports/show.blade.php',
                'public/css/buzon.css', 'public/css/report-form-fixes.css',
                'public/js/buzon.js',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless($this->groupAuthorScopesAvailable(), 422,
                'Suba app/Models/User.php actualizado: el Buzón necesita los métodos públicos de autores visibles y editables del grupo.');
        }

        $buzonMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_10_23_120000_create_buzon_entries_table.php',
            '--force' => true,
        ]];
        if ($buzonUpdateOnly) {
            // Check every runtime file before any cache clear or schema change.
            foreach ([
                $buzonMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BuzonController.php',
                'app/Http/Controllers/BeneficiaryReportController.php',
                'app/Http/Controllers/PermissionController.php',
                'app/Http/Controllers/ProyectoController.php',
                'app/Http/Middleware/PrivateBuzonResponse.php',
                'app/Http/Middleware/RecordAuditLog.php',
                'app/Http/Requests/SaveBuzonEntryRequest.php',
                'app/Models/BuzonEntry.php', 'app/Models/Proyecto.php',
                'public/css/buzon.css', 'public/js/buzon.js',
                'resources/views/buzon/form.blade.php',
                'resources/views/buzon/index.blade.php',
                'resources/views/layouts/app.blade.php',
                'resources/views/proyectos/show.blade.php',
                'resources/views/beneficiaries/summary.blade.php',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 422,
                'Falta PhpSpreadsheet. Instale las dependencias de Composer del proyecto antes de continuar.');
        }

        $summaryIndicatorMigrations = array_map(fn (string $path): array => [
            'name' => 'migrate', 'parameters' => ['--path' => $path, '--force' => true],
        ], [
            'database/migrations/2026_10_26_140000_create_summary_indicators_tables.php',
            'database/migrations/2026_10_26_150000_scope_summary_indicators_to_projects.php',
        ]);
        if ($summaryIndicatorsOnly) {
            // Check the entire upload before clearing caches or running either migration.
            foreach (array_merge(array_column(array_column($summaryIndicatorMigrations, 'parameters'), '--path'), [
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/SummaryIndicatorController.php',
                'app/Http/Controllers/BeneficiaryReportController.php',
                'app/Http/Controllers/GeneralReportController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Controllers/ServicioProgramadoController.php',
                'app/Http/Controllers/ProyectoController.php',
                'app/Models/SummaryIndicator.php', 'app/Models/Proyecto.php',
                'app/Support/SummaryIndicatorFilter.php',
                'app/Services/ReportSummaryExcelExport.php',
                'app/Services/ProgrammedServicesExcelExport.php',
                'resources/views/summary-indicators/index.blade.php',
                'resources/views/summary-indicators/form.blade.php',
                'resources/views/summary-indicators/assignments.blade.php',
                'resources/views/reports/partials/summary-indicator-filter.blade.php',
                'resources/views/reports/index.blade.php',
                'resources/views/beneficiaries/summary.blade.php',
                'resources/views/general-reports/partials/filters-and-summary.blade.php',
                'resources/views/servicios/programados.blade.php',
                'resources/views/layouts/app.blade.php',
                'resources/views/layouts/partials/configuration-menu.blade.php',
                'public/js/summary-indicator-filter.js',
                'routes/web.php', 'routes/maintenance.php',
            ]) as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class), 422,
                'Falta PhpSpreadsheet. Instale las dependencias de Composer del proyecto antes de continuar.');
        }

        $nationalityMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_10_27_120000_add_nationality_to_beneficiaries_table.php',
            '--force' => true,
        ]];
        if ($nationalityOnly) {
            // Preflight the full upload before any cache clear or schema change.
            foreach ([
                $nationalityMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Http/Requests/UpdateBeneficiaryRequest.php',
                'app/Http/Requests/UpdateBeneficiaryAttentionRequest.php',
                'app/Models/Beneficiary.php', 'config/reports.php',
                'resources/views/reports/create.blade.php',
                'resources/views/reports/show.blade.php',
                'resources/views/reports/index.blade.php',
                'resources/views/beneficiaries/summary.blade.php',
                'resources/views/reports/partials/summary-indicator-filter.blade.php',
                'public/css/beneficiary-summary.css', 'public/css/report-datatable.css',
                'public/js/summary-indicator-filter.js',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $caregiverMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_02_120000_add_caregiver_fields_to_beneficiaries.php',
            '--force' => true,
        ]];
        if ($beneficiaryUpdateOnly) {
            // Validate the entire pending upload before changing caches or the schema.
            foreach ([
                $caregiverMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BeneficiaryLookupController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Middleware/RecordAuditLog.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/UpdateBeneficiaryRequest.php',
                'app/Http/Requests/UpdateBeneficiaryAttentionRequest.php',
                'app/Http/Requests/Concerns/ValidatesBeneficiaryCaregiver.php',
                'app/Services/BeneficiaryRecurrence.php',
                'app/Models/Beneficiary.php', 'config/reports.php',
                'resources/views/reports/create.blade.php',
                'resources/views/reports/index.blade.php',
                'resources/views/reports/show.blade.php',
                'public/css/beneficiary-entry.css', 'public/css/report-datatable.css',
                'public/js/beneficiary-id-autofill.js',
                'public/js/beneficiary-voice.js',
                'public/js/beneficiary-recurrence.js',
                'public/js/record-project-filter.js',
                'routes/web.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $birthDateMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_20_000000_add_birth_date_to_beneficiaries.php',
            '--force' => true,
        ]];
        if ($birthDateOnly) {
            foreach ([
                $birthDateMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/BeneficiaryLookupController.php',
                'app/Http/Controllers/ReportController.php',
                'app/Http/Requests/StoreBeneficiaryEntryRequest.php',
                'app/Http/Requests/StoreReportRequest.php',
                'app/Http/Requests/UpdateBeneficiaryRequest.php',
                'app/Http/Requests/UpdateBeneficiaryAttentionRequest.php',
                'app/Http/Requests/UpdateReportRequest.php',
                'app/Http/Requests/ContinueReportBeneficiaryRequest.php',
                'app/Http/Requests/Concerns/CalculatesBeneficiaryAge.php',
                'app/Http/Requests/Concerns/ValidatesBeneficiaryCaregiver.php',
                'app/Models/Beneficiary.php',
                'resources/views/reports/create.blade.php',
                'resources/views/reports/show.blade.php',
                'public/js/beneficiary-id-autofill.js',
                'public/js/beneficiary-birth-date-input.js',
                'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
        }

        $buzonExportMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_23_120000_add_buzon_export_permission.php',
            '--force' => true,
        ]];
        if ($buzonRecordsExcelOnly) {
            foreach ($this->buzonRecordsExcelFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless($this->buzonRecordsExcelRuntimeAvailable(), 422,
                'Suba los controladores, servicios y modelos actualizados: faltan métodos del Buzón, listados o auditoría de eliminaciones.');
            abort_unless($this->buzonRecordsExcelPrerequisitesAvailable(), 422,
                'Este modo requiere las actualizaciones previas del Buzón y la columna birth_date en beneficiaries. Complete esas actualizaciones antes de continuar.');
            foreach ($this->buzonRecordsExcelMarkers() as $file => $markers) {
                foreach ($markers as $marker) {
                    abort_unless($this->deploymentFileContains($file, $marker), 422,
                        'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
                }
            }
        }

        $summaryProjectCodesMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_24_120000_scope_summary_indicator_codes_to_projects.php',
            '--force' => true,
        ]];
        if ($summaryProjectCodesOnly) {
            foreach ([$summaryProjectCodesMigration['parameters']['--path'],
                'app/Http/Controllers/TemporaryMaintenanceController.php',
                'app/Http/Controllers/SummaryIndicatorController.php', 'app/Models/SummaryIndicator.php',
                'resources/views/summary-indicators/form.blade.php', 'routes/maintenance.php',
            ] as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(\Illuminate\Support\Facades\Schema::hasTable('summary_indicators')
                && \Illuminate\Support\Facades\Schema::hasColumns('summary_indicators', ['id', 'proyecto_id', 'code'])
                && \Illuminate\Support\Facades\Schema::hasTable('summary_indicator_assignments'), 422,
                'Este modo requiere Indicadores Resumen ya instalados con proyecto y asignaciones. No se ejecutaron comandos.');
            foreach ([
                'app/Http/Controllers/SummaryIndicatorController.php' => ["unique('summary_indicators', 'code')", 'en el proyecto seleccionado.'],
                'resources/views/summary-indicators/form.blade.php' => ['Puede utilizar el mismo código en otros proyectos.'],
            ] as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
            }
        }

        $buzonAgeGroupMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_25_120000_add_age_group_to_buzon_entries.php', '--force' => true,
        ]];
        if ($buzonAgeGroupOnly) {
            foreach ($this->buzonAgeGroupFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(\Illuminate\Support\Facades\Schema::hasTable('buzon_lists')
                && \Illuminate\Support\Facades\Schema::hasColumns('buzon_entries',
                    ['proyecto_id', 'created_by', 'age', 'buzon_list_id', 'submitted_via_public_link', 'public_recipient_id', 'version']),
                422, 'Este modo requiere el Buzón y sus listados ya instalados. No se ejecutaron comandos.');
            abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('beneficiaries', 'birth_date'),
                422, 'Este modo requiere la fecha de nacimiento de beneficiarios ya instalada. No se ejecutaron comandos.');
            foreach (['app/Models/BuzonEntry.php', 'app/Http/Requests/SaveBuzonEntryRequest.php',
                'app/Http/Requests/SavePublicBuzonEntryRequest.php', 'app/Http/Controllers/BuzonController.php',
                'app/Http/Controllers/PublicBuzonController.php', 'app/Services/BuzonDataTable.php',
                'resources/views/buzon/form.blade.php', 'resources/views/buzon/public/form.blade.php',
                'resources/views/buzon/partials/entries.blade.php', 'public/js/buzon-table.js'] as $file) {
                abort_unless($this->deploymentFileContains($file, 'age_group'), 422,
                    'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
            }
            foreach ([
                'resources/views/reports/create.blade.php' => 'beneficiary_birth_date_manual',
                'public/js/beneficiary-birth-date-input.js' => 'SiaBirthDateInput',
                'public/js/beneficiary-id-autofill.js' => 'manualRevision',
                'resources/views/buzon/lists/index.blade.php' => 'buzon-lists-table.js',
                'public/js/buzon-lists-table.js' => 'serverSide: true',
                'app/Services/BuzonListsDataTable.php' => 'recordsFiltered',
            ] as $file => $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
            }
        }

        $projectIndicatorExclusionMigration = ['name' => 'migrate', 'parameters' => [
            '--path' => 'database/migrations/2026_11_26_120000_scope_beneficiary_exclusion_to_project_indicators.php', '--force' => true,
        ]];
        if ($projectIndicatorExclusionOnly) {
            foreach ($this->projectIndicatorExclusionFiles() as $file) {
                abort_unless($this->deploymentFileExists($file), 422, 'Suba el archivo '.$file.' antes de continuar.');
            }
            abort_unless(\Illuminate\Support\Facades\Schema::hasColumns('indicadores', ['id', 'excluir_reporte_beneficiarios'])
                && \Illuminate\Support\Facades\Schema::hasColumns('indicador_proyecto', ['id', 'indicador_id', 'proyecto_id'])
                && \Illuminate\Support\Facades\Schema::hasColumn('buzon_entries', 'age_group'), 422,
                'Este modo requiere los indicadores por proyecto y el grupo de edad del Buzón ya instalados. No se ejecutaron comandos.');
            foreach ($this->projectIndicatorExclusionMarkers() as $file => $markers) foreach ($markers as $marker) {
                abort_unless($this->deploymentFileContains($file, $marker), 422,
                    'El archivo '.$file.' no contiene la actualización esperada. Suba su versión actual antes de continuar.');
            }
            abort_if($this->deploymentFileContains('resources/views/indicadores/form.blade.php', 'name="excluir_reporte_beneficiarios"'),
                422, 'Suba el formulario de Indicadores actualizado: la exclusión ya no se configura en el catálogo general.');
            abort_unless($this->projectIndicatorExclusionRuntimeAvailable(), 422,
                'Suba los modelos actualizados y los formularios con Grupo de edad primero. No se ejecutaron comandos.');
        }

        $cacheCommands = [
            ['name' => 'optimize:clear', 'parameters' => []],
            ['name' => 'cache:clear', 'parameters' => []],
        ];

        $migrationCommands = [
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_05_120000_create_donantes_proyectos_indicadores_tables.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_06_120000_link_users_projects_and_reports.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_06_130000_create_actividades_servicios_tables.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_07_090000_replace_indicator_population_with_age_range.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_07_100000_link_reports_to_activities_and_services.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_11_120000_create_system_settings_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_13_120000_create_project_location_tables.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_17_160000_add_profile_photo_to_users_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_17_170000_add_can_mark_reported_to_users_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_18_120000_create_sector_project_structure.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_20_120000_add_estatus_to_sectors_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_20_130000_create_user_groups_and_link_users.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_27_120000_add_informed_consent_to_beneficiaries_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_08_28_120000_add_nombre_alias_to_proyectos_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_02_115244_create_permission_tables.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_02_120000_sync_legacy_user_roles_with_spatie.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_02_121000_create_core_permissions.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_02_122000_add_report_management_permissions.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_03_130000_add_email_two_factor_authentication.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_04_120000_add_backup_management_permissions.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_04_130000_add_report_output_permissions.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_07_120000_remove_mark_reported_role_permission.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_10_120000_create_indicator_groups_and_link_indicators.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_10_130000_add_nombre_corto_to_indicadores_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_11_120000_create_user_group_user_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_15_120000_create_audit_logs_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_16_150000_create_case_management_tables.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_16_170000_extend_case_forms_and_create_families.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_18_120000_add_excluir_reporte_beneficiarios_to_indicadores_table.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_28_120000_add_reporting_period_to_reports.php',
                '--force' => true,
            ]],
            ['name' => 'migrate', 'parameters' => [
                '--path' => 'database/migrations/2026_09_28_130000_create_reporting_periods_table.php',
                '--force' => true,
            ]],
            ['name' => 'db:seed', 'parameters' => [
                '--class' => 'Database\\Seeders\\IndicatorGroupSeeder',
                '--force' => true,
            ]],
            ['name' => 'db:seed', 'parameters' => [
                '--class' => 'Database\\Seeders\\ActividadSeeder',
                '--force' => true,
            ]],
            ['name' => 'db:seed', 'parameters' => [
                '--class' => 'Database\\Seeders\\ServicioSeeder',
                '--force' => true,
            ]],
            ['name' => 'backup:automatic', 'parameters' => []],
        ];

        $excelImportCommands = [
            ['name' => 'db:seed', 'parameters' => [
                '--class' => 'Database\\Seeders\\ImportarRegistrosExcelSeeder',
                '--force' => true,
            ]],
        ];

        $warmupCommands = [
            ['name' => 'config:cache', 'parameters' => []],
            ['name' => 'route:cache', 'parameters' => []],
            ['name' => 'view:cache', 'parameters' => []],
        ];

        $cacheOnly = request()->boolean('only_cache') || request('only') === 'cache';
        $excelOnly = request('only') === 'excel';
        $includeExcel = $excelOnly || request()->boolean('import_excel');

        $selectedMigrations = match (true) {
            $coordinatorExcelOnly => [$coordinatorExcelMigration],
            $buzonFullExportOnly => [$buzonCoordinatorExportMigration],
            $periodPaginationOnly || $listNumberExcelOnly || $connectedUsersOnly => [],
            $projectIndicatorExclusionOnly => [$projectIndicatorExclusionMigration],
            $buzonAgeGroupOnly => [$buzonAgeGroupMigration],
            $summaryProjectCodesOnly => [$summaryProjectCodesMigration],
            $buzonRecordsExcelOnly => [$buzonExportMigration],
            $birthDateOnly => [$birthDateMigration],
            $buzonPublicOnly => $buzonPublicMigrations,
            $buzonListsOnly => [$buzonListsMigration],
            $buzonRecordsOnly => [$buzonPermissionsMigration],
            $beneficiaryUpdateOnly => [$caregiverMigration],
            $nationalityOnly => [$nationalityMigration],
            $summaryIndicatorsOnly => $summaryIndicatorMigrations,
            $buzonUpdateOnly => [$buzonMigration],
            $projectPlacesOnly => [$projectPlacesMigration],
            $reportUpdateOnly => [],
            $siaUpdateOnly => array_merge([$presenceMigration], $notificationMigrations),
            $notificationsOnly => $notificationMigrations,
            $liveMaintenanceOnly => [$presenceMigration],
            $serviceReportsOnly => [$serviceReportMigration],
            $associatedIndicatorsOnly => [$associatedIndicatorMigration],
            $periodsOnly => $periodMigrations,
            $permissionsOnly => [$permissionMigration],
            $groupEditingOnly => [$groupEditingMigration],
            $cacheOnly || $excelOnly => [],
            default => array_merge($migrationCommands, [$permissionMigration]),
        };
        $commands = array_merge(
            $cacheCommands,
            $selectedMigrations,
            $includeExcel ? $excelImportCommands : [],
            $warmupCommands,
        );

        $results = $permissionsOnly ? [
            'PERMISOS DE BENEFICIARIOS: se ejecutará únicamente la nueva migración de permisos y se reconstruirán las cachés. No se importarán ni modificarán registros o beneficiarios.',
            'Se conservan editar registros y eliminar registros. Se crean editar beneficiarios y eliminar beneficiarios heredando inicialmente las asignaciones correspondientes.',
        ] : ($groupEditingOnly ? [
            'EDICIÓN CRUZADA DE GRUPOS: se ejecutará únicamente la migración que agrega la columna allow_member_editing a user_groups y se reconstruirán las cachés. No se importarán ni modificarán registros o beneficiarios.',
            'Luego de aplicar esta migración, active "Edición cruzada entre miembros" en el grupo de usuarios correspondiente para permitir que los coordinadores editen registros de sus compañeros de grupo.',
        ] : []);
        if ($reportUpdateOnly) {
            $results = [
                'ACTUALIZACIÓN DE INFORMES, PANEL Y REGISTROS: se comprueban los archivos y se reconstruyen únicamente las cachés.',
                'Incluye período en el Excel de beneficiarios, botones verdes de exportación junto a los filtros, etiquetas cortas del panel y selección obligatoria del proyecto al registrar.',
                'Actualiza el informe de beneficiarios: Proyectos aparece primero, admite selección múltiple y Seleccionar todos. Los períodos, indicadores, resúmenes, fechas, ubicaciones y demás opciones se limitan a esos proyectos y al estado de reporte, respetando los permisos existentes.',
                'Al aplicar los proyectos se conserva el estado de reporte y se reinician los filtros posteriores. El informe, el Excel y la actualización de reportados conservan los proyectos seleccionados.',
                'No se ejecutan migraciones, seeders ni importaciones. La parroquia 23 de Enero ya fue corregida manualmente en el servidor y no se modifica.',
                'No se modifican registros, beneficiarios, proyectos, asignaciones, permisos, períodos, cierres, bloqueos ni avisos programados.',
                'Al finalizar, recargue SIA con Ctrl + F5 para cargar los archivos actualizados.',
            ];
        }
        if ($siaUpdateOnly) {
            $results = [
                'ACTUALIZACIÓN SIA: se ejecutan únicamente las tres migraciones de presencia y notificaciones, en orden, y se reconstruyen las cachés.',
                'Se crean user_presences, system_notifications y el permiso Recibir notificaciones, asignado inicialmente a admin, coordinator y reporter.',
                'No se ejecutan seeders ni importaciones. No se modifican registros, beneficiarios, equipos, servicios entregados, períodos ni cierres.',
                'No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados.',
                'Las migraciones ya aplicadas se omiten. Repetir este modo conserva los permisos retirados y los avisos existentes.',
                'Al finalizar, recargue SIA con Ctrl + F5 para cargar el menú, el footer y las notificaciones actualizados.',
            ];
        }
        if ($notificationsOnly) {
            $results = [
                'NOTIFICACIONES: se ejecutan únicamente las dos migraciones de notificaciones y se reconstruyen las cachés.',
                'Se crea la bandeja de avisos y el permiso Recibir notificaciones, asignado inicialmente a admin, coordinator y reporter.',
                'No se ejecutan seeders ni importaciones; no se modifican registros, beneficiarios, equipos ni bloqueos.',
            ];
        }
        if ($liveMaintenanceOnly) {
            $results = [
                'MANTENIMIENTO EN VIVO: se crea únicamente la tabla de presencia y se reconstruyen las cachés.',
                'No se ejecutan seeders ni importaciones. No se modifican registros, beneficiarios, permisos ni el estado de bloqueo.',
                'Repetir este modo conserva los bloqueos y avisos programados.',
            ];
        }
        if ($periodsOnly) {
            $results = [
                'PERÍODOS: se ejecutarán únicamente las dos migraciones de períodos, en orden, y se reconstruirán las cachés.',
                'No se ejecutan seeders ni importaciones. No se asignan períodos a registros anteriores ni se cierra ningún período.',
                'Las migraciones ya aplicadas se omiten; repetir este modo conserva los períodos y cierres guardados.',
            ];
        }
        if ($associatedIndicatorsOnly) {
            $results = [
                'INDICADORES ASOCIADOS: se ejecutará únicamente la migración de indicadores asociados y se reconstruirán las cachés.',
                'Se crean las tablas indicador_proyecto_asociados y report_indicator_copies. No se ejecutan seeders ni importaciones, ni se duplican registros durante este mantenimiento.',
                'No se modifican registros, beneficiarios, períodos ni cierres existentes. Las asociaciones se configuran desde Indicadores asociados → Gestionar.',
                'Si la migración ya fue aplicada, se omite. Repetir este modo conserva las asociaciones y copias guardadas.',
            ];
        }
        if ($serviceReportsOnly) {
            $results = [
                'INFORMES POR SERVICIOS: se ejecutará únicamente la migración de permisos de informes por servicios y se reconstruirán las cachés.',
                'Se crean ver informes por servicios y exportar informes por servicios excel, asignados inicialmente al rol Administrador.',
                'No se ejecutan seeders ni importaciones. No se modifican registros, beneficiarios, servicios entregados, períodos ni cierres.',
                'Si la migración ya fue aplicada, se omite. Repetir este modo conserva los permisos y asignaciones guardados.',
                'La consulta muestra servicios seleccionados en registros con beneficiarios. No se infieren entregas ni cantidades a partir de actividades.',
            ];
        }
        if ($projectPlacesOnly) {
            $results = [
                'LUGARES POR PROYECTO: se ejecuta únicamente la migración que crea lugar_proyecto y se reconstruyen las cachés.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se modifican registros, beneficiarios ni el catálogo de lugares.',
                'No se asignan lugares automáticamente. Antes de habilitar los registros, edite cada proyecto y seleccione sus Lugares del proyecto. Sin selección no se ofrecen lugares del catálogo.',
                'Se conservan las ubicaciones históricas y la atención comunitaria por parroquia. Un indicador asociado puede seleccionarse también como principal en su sector.',
                'No se modifican permisos, períodos, cierres, bloqueos ni avisos programados. Repetir este modo omite la migración ya aplicada y conserva las asignaciones guardadas.',
                'Al finalizar, recargue SIA con Ctrl + F5 y configure los lugares de cada proyecto antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($buzonUpdateOnly) {
            $results = [
                'ACTUALIZACIÓN BUZÓN Y EXCEL DE BENEFICIARIOS: se ejecuta únicamente la migración del Buzón y se reconstruyen las cachés.',
                'Se crea buzon_entries y el permiso Buzon, asignado inicialmente al rol Administrador. Cada formulario permanece separado de los beneficiarios y no genera copias de otros indicadores.',
                'Incluye la columna Cédula en el Excel del informe de beneficiarios solo para administradores; no se incluye para coordinadores ni registradores.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se modifican registros, beneficiarios, catálogos, asignaciones de proyectos, períodos ni cierres existentes.',
                'No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados.',
                'La migración ya aplicada se omite. Repetir este modo conserva los formularios y los permisos que haya concedido o retirado después de instalar el Buzón.',
                'Al finalizar, recargue SIA con Ctrl + F5. Revise el permiso Buzon en Roles o Usuarios antes de dar acceso a otras personas.',
            ];
        }
        if ($summaryIndicatorsOnly) {
            $results = [
                'INDICADORES RESUMEN POR PROYECTO: se ejecutan únicamente las dos migraciones de Indicadores Resumen, en orden, y se reconstruyen las cachés.',
                'Se crean summary_indicators y summary_indicator_assignments y se añade el proyecto del resumen. No se crean asignaciones automáticas ni se deducen proyectos de pruebas anteriores.',
                'Los resúmenes anteriores conservan sus asignaciones y quedan con proyecto pendiente hasta confirmarlo en Editar. Los nuevos requieren proyecto y solo admiten indicadores de ese proyecto.',
                'Incluye el filtro Indicadores Resumen en Registros, Beneficiarios, Informes generales, por indicadores y por servicios, con sus exportaciones y permisos existentes.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se modifican registros, beneficiarios, indicadores originales, Buzón, permisos, períodos ni cierres existentes.',
                'No se modifica el formulario /reportes/nuevo. No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados.',
                'Las migraciones ya aplicadas se omiten. Repetir este modo conserva los resúmenes, sus proyectos y asignaciones guardadas.',
                'Al finalizar, recargue SIA con Ctrl + F5. Configure los resúmenes desde Configuración → Proyectos → Indicadores Resumen antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($nationalityOnly) {
            $results = [
                'NACIONALIDAD DE BENEFICIARIOS Y DISEÑO DE FILTROS: se ejecuta únicamente la migración de nacionalidad y se reconstruyen las cachés de configuración, rutas y vistas.',
                'Se añade beneficiaries.nationality como columna opcional. No se rellena la nacionalidad de beneficiarios anteriores ni se deduce a partir de la cédula.',
                'Incluye el selector de nacionalidad con Venezolana predeterminada para nuevos beneficiarios, otras nacionalidades frecuentes, Otra y Sin especificar. Se conservan los valores guardados al editar.',
                'Actualiza el orden de los filtros en Registros, los pares de fechas en Beneficiarios y la opción Seleccionar todos del multiselect Indicadores Resumen.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se modifican registros, beneficiarios existentes, indicadores, resúmenes, asignaciones de proyectos, Buzón, permisos, períodos ni cierres.',
                'No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados.',
                'La migración ya aplicada se omite. Repetir este modo conserva las nacionalidades registradas y las configuraciones guardadas.',
                'Este modo no instala Indicadores Resumen: si esa actualización sigue pendiente, ejecute primero only=indicadores-resumen con el token correspondiente.',
                'Al finalizar, recargue SIA con Ctrl + F5 y revise el formulario de registro y los filtros antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($beneficiaryUpdateOnly) {
            $results = [
                'ACTUALIZACIÓN DE BENEFICIARIOS Y REGISTROS: se comprueban los archivos, se ejecuta únicamente la migración del cuidador y se reconstruyen las cachés.',
                'Se agregan caregiver_national_id, caregiver_full_name y caregiver_relationship como columnas opcionales. No se rellenan datos de beneficiarios anteriores.',
                'Incluye nombre y apellido obligatorios, datos del cuidador para menores de 18 años, selector de parentesco, cédula primero, autocompletado autorizado y dictado actualizado.',
                'Las nuevas atenciones calculan Recurrente dentro del mismo proyecto, aunque cambien el indicador o el lugar. No se reclasifican los registros históricos durante este mantenimiento.',
                'El primer filtro de /reportes es Proyectos, con selección múltiple y Seleccionar todos. Se aplica al listado y a las exportaciones, conservando los permisos y la visibilidad de equipos.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se modifican registros históricos, Buzón, permisos, asignaciones de proyectos, períodos ni cierres.',
                'No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados.',
                'La migración ya aplicada se omite. Repetir este modo conserva los datos del cuidador y las configuraciones guardadas.',
                'Este modo presupone las actualizaciones anteriores del servidor, incluida nacionalidad. No ejecuta todas las migraciones pendientes.',
                'Al finalizar, recargue SIA con Ctrl + F5 y verifique registro, dictado, recurrencia y filtro de proyectos antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($buzonRecordsOnly) {
            $results = [
                'ACTUALIZACIÓN DE BUZÓN Y CONTINUACIÓN DE REGISTROS: se comprueban los archivos, se ejecuta únicamente la nueva migración de permisos del Buzón y se reconstruyen las cachés.',
                'Crea ver buzon, crear buzon, editar buzon y eliminar buzon, asignados inicialmente al rol Administrador. Los roles y usuarios con Buzon conservan ver, crear y editar; no reciben eliminar automáticamente.',
                'Editar y eliminar requieren también ver buzon y respetan los proyectos asignados. Crear puede concederse sin permitir la consulta de opiniones anteriores.',
                'Los usuarios consultan únicamente opiniones propias y de sus grupos activos, dentro de sus proyectos. Modificar o eliminar opiniones de compañeros requiere compartir un grupo activo con edición cruzada habilitada, además del permiso de la acción. Los administradores conservan el alcance global con los permisos correspondientes.',
                'Incluye Continuar agregando beneficiarios únicamente en el detalle del registro, al entrar por Ver: se recupera el mismo listado y su período, respetando permisos, revisión, cierres e indicadores asociados.',
                'Continuar requiere editar registros y ver detalle de registros, tanto para mostrar el botón como para abrir y guardar. No exige registrar actividad: ese permiso sigue controlando la creación de registros nuevos. Las consultas de cédula y recurrencia de continuación se autorizan dentro del registro permitido.',
                'Los datos del cuidador son opcionales para menores de 18 años al registrar, continuar o editar. Se validan el formato, la longitud y las opciones de los datos que se proporcionen; no se borran datos históricos durante este mantenimiento.',
                'No se ejecutan seeders, importaciones ni correcciones de parroquias. No se crean, eliminan, unen ni reclasifican registros, beneficiarios u opiniones durante este mantenimiento.',
                'No se activa ni se cancela el mantenimiento: se conservan los bloqueos y avisos programados. No se modifican asignaciones de proyectos, períodos ni cierres.',
                'La migración ya aplicada se omite. Repetir este modo conserva los permisos concedidos o retirados después de la actualización.',
                'Este modo presupone las actualizaciones anteriores del servidor, incluido el Buzón y los datos del cuidador. No ejecuta todas las migraciones pendientes.',
                'Al finalizar, recargue SIA con Ctrl + F5, revise los cuatro permisos en Roles y pruebe continuar un listado antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($buzonListsOnly) {
            $results = [
                'ACTUALIZACIÓN DE LISTADOS DEL BUZÓN Y AVISO DE CIERRE: se comprueban los archivos y las referencias principales del despliegue, se ejecuta únicamente la nueva migración de listados y se reconstruyen las cachés.',
                'La migración crea buzon_lists y agrega buzon_list_id opcional en buzon_entries. No agrupa, modifica ni elimina opiniones históricas.',
                'Las nuevas cargas conservan un listado por proyecto: formulario limpio después de guardar, opiniones debajo, consulta posterior, continuación y edición o eliminación individual con los permisos correspondientes.',
                'Se conservan los cuatro permisos existentes del Buzón, los proyectos asignados y la visibilidad por autor o grupo activo. Modificar opiniones de compañeros o agregar a sus listados requiere edición cruzada habilitada y el permiso de la acción. Crear sin ver sigue sin permitir consultar opiniones anteriores.',
                'Incluye el aviso al iniciar sesión desde cinco días antes del último día del mes, hasta fin de mes, en America/Caracas, solo para el período configurado abierto. Se muestra una vez por acceso, también después del código de correo o al recuperar sesión con Recordarme.',
                'El aviso no cierra períodos, no cambia permisos ni envía datos al donante. Este mantenimiento tampoco activa ni cancela bloqueos o avisos programados.',
                'No se ejecutan seeders, importaciones, correcciones de parroquias ni migraciones de permisos. No se crean ni se eliminan registros, beneficiarios, opiniones o listados durante este mantenimiento; solo se añade la estructura para las nuevas cargas.',
                'La migración ya aplicada se omite. Repetir este modo conserva los listados, sus opiniones, permisos y cierres guardados.',
                'Este modo presupone las actualizaciones anteriores del servidor, incluido el Buzón y sus cuatro permisos. No ejecuta todas las migraciones pendientes.',
                'Al finalizar, recargue SIA con Ctrl + F5 y pruebe crear, consultar y retomar un listado antes de retirar el mantenimiento manualmente. El aviso de cierre no aparecerá fuera de su ventana de fechas.',
            ];
        }
        if ($buzonPublicOnly) {
            $results = [
                'ACTUALIZACIÓN DE BUZÓN PÚBLICO, QR Y LOGOS DE DONANTES: se comprueban los archivos y las actualizaciones previas, se ejecutan únicamente tres migraciones y se reconstruyen las cachés.',
                'Se agregan submitted_via_public_link y public_recipient_id al Buzón, y logo_path a Donantes. Las opiniones anteriores conservan sus autores y quedan identificadas como internas; no se les asigna un responsable externo.',
                'Incluye enlace público firmado por proyecto, formulario sin inicio de sesión, columnas Usuario y Origen, confirmación de guardado y redirección a https://asonacop.org/ después de cinco segundos.',
                'Se agrega public_submission_key opcional y único a las opiniones. Cada formulario público lleva un identificador de envío: los reintentos del mismo formulario no crean otra opinión. También se bloquea el doble clic en Enviar. No se comparan nombres ni comentarios para unir opiniones de personas distintas.',
                'La confirmación Gracias por su opinión, fue registrada satisfactoriamente aparece solo después de guardar. No se borran ni se unen duplicados ya existentes; su revisión sigue siendo manual y sujeta a permisos.',
                'La retroalimentación aparece primero con opciones de radio: Sugerencia, Comentario, Queja y Solicitud. Nombre y teléfono están siempre visibles en formularios internos y públicos, y solo son obligatorios para Solicitud; las demás opciones siguen permitiendo anonimato. Los contactos históricos se conservan. Esta mejora no agrega otra migración.',
                'Género y Afrodescendiente son grupos de radio opcionales, con No indicado predeterminado y diseño compacto. Se conservan las selecciones históricas y el dictado puede seleccionar estas opciones. No cambian los valores almacenados ni se agregan categorías.',
                'El enlace externo solo permite enviar opiniones: no muestra opiniones anteriores, listados ni datos internos. Respeta proyecto activo, disponibilidad del responsable y mantenimiento, con límites de envío y protección CSRF.',
                'Los QR se generan en el navegador y se descargan como PNG, sin enviar enlaces a servicios externos. Comparta los generados desde el servidor publicado, no los de localhost.',
                'El logo del donante se configura en Donantes, no en Proyectos. El QR muestra el donante a la izquierda y ASONACOP a la derecha, sobre una placa blanca central. Sin donante se mantiene solo ASONACOP; si falla ASONACOP se ofrece el QR sin logos, nunca el donante solo. El logo del donante se puede reemplazar o quitar desde Editar donante.',
                'No se ejecutan seeders, importaciones, correcciones de parroquias ni migraciones de permisos. No se crean, eliminan, agrupan ni reclasifican registros, beneficiarios, opiniones o listados durante este mantenimiento.',
                'Se conservan los cuatro permisos del Buzón, los proyectos asignados y la visibilidad por autor o grupo activo. Las opiniones externas quedan dentro del alcance del responsable del enlace y sus grupos; modificar las de compañeros sigue requiriendo edición cruzada y el permiso correspondiente.',
                'No se activa ni se cancela el mantenimiento: se conservan bloqueos, avisos programados, períodos y cierres. Tampoco se modifican las asignaciones ni se envían datos al donante.',
                'Las migraciones ya aplicadas se omiten. Repetir este modo conserva opiniones, logos, listados, permisos y enlaces existentes. No ejecuta todas las migraciones pendientes.',
                'Este modo presupone el Buzón instalado con sus cuatro permisos y listados. Conserve el directorio privado storage del servidor y no cambie APP_KEY al publicar.',
                'Al finalizar, recargue SIA con Ctrl + F5, cargue el logo en Donantes, genere un QR y pruebe el enlace en una ventana privada. Revise Usuario, Origen y permisos antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($birthDateOnly) {
            $results = [
                'FECHA DE NACIMIENTO DE BENEFICIARIOS: se agrega birth_date y se reconstruyen las cachés.',
                'La fecha de nacimiento es obligatoria para registrar o editar personas. La edad se calcula a la fecha de atención, también en el servidor.',
                'No se rellenan fechas de nacimiento ni se recalculan edades de registros anteriores durante este mantenimiento.',
                'No se genera ni se instala el código de beneficiario.',
                'No se ejecutan seeders, importaciones ni otras migraciones. Se conservan permisos, bloqueos y avisos programados.',
                'Puede repetir este modo: la migración ya aplicada se omite. Al finalizar recargue SIA con Ctrl + F5.',
            ];
        }
        if ($buzonRecordsExcelOnly) {
            $results = [
                'ACTUALIZACIÓN DE BUZÓN, REGISTROS Y EXCEL: se comprueban los archivos, métodos y estructura previa, se ejecuta únicamente la migración del permiso exportar buzon y se reconstruyen las cachés.',
                'Incluye Buzón público en su submenú, generación de enlaces y QR con logos, y consulta exclusiva de opiniones externas. El Buzón principal conserva su consulta general y ya no muestra el generador de enlaces.',
                'La DataTable del Buzón permite buscar y exportar todos los resultados filtrados a PDF y Excel. Se mantienen los proyectos, autores, grupos activos y las reglas de edición cruzada para modificar o eliminar.',
                'exportar buzon se asigna inicialmente al rol Administrador. Los demás roles deben recibirlo desde Roles. No se concede eliminar buzon ni se cambian los otros permisos existentes.',
                'Incluye Consultar listados en Registros: una fila por listado original, sin unir cargas. Ver listado requiere el permiso de detalle; continuar agregando sigue dentro del detalle y requiere editar registros.',
                'Eliminar un registro o beneficiario requiere un motivo. La bitácora conserva las identidades eliminadas y el motivo en la misma transacción; solo administradores pueden consultarlos. No se rellenan motivos ni datos de eliminaciones anteriores.',
                'El Excel de beneficiarios incluye Nombre y apellido completo y Fecha de nacimiento junto a Cédula, solo para administradores. Respeta los filtros y conserva los códigos geográficos al final. Los datos históricos faltantes permanecen vacíos.',
                'birth_date ya debe existir: este modo no repite su actualización ni calcula fechas de nacimiento. No instala todas las migraciones pendientes.',
                'No se ejecutan seeders, importaciones, correcciones de parroquias, respaldos automáticos ni otras migraciones. No se crean, eliminan, unen ni reclasifican registros, beneficiarios, opiniones o listados durante este mantenimiento.',
                'No se activa ni se cancela el mantenimiento. Se conservan bloqueos y avisos programados, períodos, cierres, proyectos asignados, logos y enlaces firmados existentes. No cambie APP_KEY ni sobrescriba .env o storage al publicar.',
                'La migración ya aplicada se omite. Repetir este modo conserva los permisos concedidos o retirados posteriormente.',
                'Suba todos los archivos actualizados, no solo este controlador: el mantenimiento valida el despliegue, pero no instala el código. Al finalizar use Ctrl + F5, revise Roles y pruebe Buzón público, exportaciones, listados y la confirmación con motivo antes de retirar el bloqueo manualmente.',
            ];
        }
        if ($summaryProjectCodesOnly) {
            $results = [
                'CÓDIGOS DE INDICADORES RESUMEN POR PROYECTO: se comprueban los archivos y la estructura previa, se ejecuta únicamente la nueva migración de índices y se reconstruyen las cachés.',
                'El mismo código puede utilizarse en proyectos diferentes. Dentro de un proyecto sigue siendo único, tanto al crear como al editar. Los duplicados del mismo proyecto muestran un mensaje en español.',
                'La restricción global de code se sustituye por una restricción única de proyecto + código. No se borran, renombran ni reasignan resúmenes; se conservan sus IDs y asignaciones.',
                'No se modifican indicadores originales, registros, beneficiarios, filtros, permisos, proyectos, períodos ni cierres. Cada resumen continúa agrupando únicamente indicadores de su propio proyecto.',
                'No se ejecutan seeders, importaciones ni otras migraciones. No se activa ni se cancela el mantenimiento; se conservan bloqueos y avisos programados.',
                'La migración ya aplicada se omite. No instala todas las migraciones pendientes. Suba también SummaryIndicatorController y el formulario actualizado: limpiar caché no sustituye los archivos.',
                'Al finalizar recargue SIA con Ctrl + F5 y pruebe crear el mismo código en otro proyecto. Repetirlo dentro del mismo proyecto debe seguir rechazándose.',
            ];
        }
        if ($buzonAgeGroupOnly) {
            $results = [
                'GRUPO DE EDAD DEL BUZÓN: se comprueban los archivos y la estructura previa, se ejecuta únicamente la migración de age_group y se reconstruyen las cachés.',
                'Los formularios internos y públicos permiten seleccionar NNA (menores de 18 años), Adultos (18 años o más) o No indicado. La edad exacta sigue siendo opcional; si se proporciona, debe coincidir con el grupo elegido.',
                'Consultar opiniones permite filtrar por grupo de edad. La consulta, los totales, la búsqueda y las exportaciones PDF/Excel respetan ese filtro, los proyectos y la visibilidad por usuario o grupo activo.',
                'Los registros históricos conservan sus datos y quedan con el nuevo campo sin indicar. No se asignan grupos automáticamente ni se crean, eliminan o reclasifican opiniones.',
                'Incluye la DataTable de Consultar listados y su total inferior; esta parte no requiere otra migración.',
                'Incluye fecha de nacimiento manual de beneficiarios: escriba DD/MM/AAAA; las barras se agregan automáticamente, se valida la fecha y se conserva el cálculo de edad a la fecha de atención. birth_date ya debe existir: este modo no repite su migración ni rellena fechas históricas.',
                'No se ejecutan seeders, importaciones ni otras migraciones. No se modifican permisos, proyectos asignados, beneficiarios, períodos ni cierres. No se activa ni se cancela el mantenimiento; se conservan bloqueos y avisos programados.',
                'La migración ya aplicada se omite. No se ejecutan todas las migraciones pendientes. Suba todos los archivos actualizados, no solo este controlador; no sobrescriba .env ni storage ni cambie APP_KEY. Al finalizar recargue con Ctrl + F5 y pruebe la fecha manual, los listados y guardar, editar, filtrar y exportar opiniones NNA y Adultos antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($projectIndicatorExclusionOnly) {
            $results = [
                'EXCLUSIÓN DE INDICADORES POR PROYECTO Y AJUSTES DE FORMULARIOS: se comprueban los archivos, modelos y estructura previa, se ejecuta únicamente la nueva migración de exclusión por proyecto y se reconstruyen las cachés.',
                'Excluir para reportes de beneficiarios se configura en Editar indicador del proyecto, no en el catálogo general. El mismo indicador puede excluirse en un proyecto e incluirse en otro de forma independiente.',
                'La migración agrega excluir_reporte_beneficiarios en indicador_proyecto y copia una sola vez las exclusiones actuales del catálogo a sus asignaciones existentes, incluidas las inactivas. Se conservan los IDs, metas, estados y fechas de actualización. El campo anterior se conserva como referencia, pero ya no controla los reportes.',
                'Después de migrar puede marcar o desmarcar cada asignación. Las nuevas asignaciones no heredan automáticamente la exclusión del catálogo. Repetir este modo omite la migración aplicada y no restaura decisiones modificadas posteriormente.',
                'El Informe de beneficiarios, sus filtros, fechas disponibles, totales, Excel y Marcar como reportado respetan la exclusión por proyecto, al igual que los conteos de beneficiarios del Panel. Los registros permanecen disponibles en Registros de actividades. Se mantiene el alcance actual de Informes generales y por indicadores.',
                'Incluye consultar y exportar un solo día: Desde y Hasta pueden ser iguales, tanto en fechas de atención como de registro, en Beneficiarios, Informes generales y por indicadores. Se incluye todo el día seleccionado y se siguen rechazando rangos invertidos.',
                'Incluye Grupo de edad primero en los formularios interno y público del Buzón, antes de la retroalimentación. Se conserva el valor guardado y la opción No indicado; no se reclasifican opiniones. No se repite la migración del Buzón.',
                'No se ejecutan seeders, importaciones, correcciones geográficas, respaldos automáticos ni otras migraciones. No se crean, eliminan, unen ni modifican registros, beneficiarios u opiniones durante este mantenimiento; solo se traslada la configuración de exclusión.',
                'No se modifican permisos, asignaciones de usuarios a proyectos, períodos ni cierres. No se activa ni se cancela el mantenimiento; se conservan bloqueos y avisos programados.',
                'Suba todos los archivos modificados y nuevos, no solo este controlador. No sobrescriba .env ni storage ni cambie APP_KEY. Al finalizar recargue con Ctrl + F5 y pruebe la exclusión independiente, el filtro de un solo día y los formularios del Buzón antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($periodPaginationOnly) {
            $results = [
                'CORRECCIÓN DE PAGINACIÓN DE LISTADOS: se comprueban los archivos actualizados y se reconstruyen únicamente las cachés.',
                'Al consultar listados por proyecto y período, los enlaces de las páginas siguientes eliminan el período vacío y renumeran la selección. Se conservan los demás filtros.',
                'También se aceptan las direcciones anteriores con períodos en índices numéricos discontinuos. Se mantiene la validación de períodos, el máximo de 240 entradas y el rechazo de estructuras inválidas.',
                'No se ejecutan migraciones, seeders, importaciones ni respaldos automáticos. No se modifican registros, beneficiarios, opiniones, permisos, proyectos, períodos ni cierres.',
                'No se activa ni se cancela el mantenimiento; se conservan los bloqueos y avisos programados. Este modo no instala otras actualizaciones pendientes del Buzón ni del sistema.',
                'Suba app/Support/ReportPeriod.php y app/Http/Controllers/ReportController.php además de este controlador. Limpiar caché no instala los archivos. No sobrescriba .env ni storage ni cambie APP_KEY.',
                'Puede repetir este modo. Al finalizar recargue con Ctrl + F5 y pruebe FUNDANA, Octubre 2026 y las páginas 2 y siguientes antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($listNumberExcelOnly) {
            $results = [
                'EXCEL DE BENEFICIARIOS CON NÚMERO DE LISTADO Y PAGINACIÓN: se comprueban los archivos y la estructura previa, y se reconstruyen únicamente las cachés.',
                'El Excel incluye Número de listado en cada beneficiario, antes de los tres códigos geográficos. Corresponde al número original que aparece en Listados guardados, no al ID del beneficiario ni al número de fila.',
                'Se conservan filtros, exclusiones por proyecto y permisos. Los datos personales siguen limitados a administradores. No se unen listados ni se multiplican beneficiarios.',
                'Incluye la corrección de paginación: al navegar entre páginas se conservan proyecto, período y demás filtros, sin el error provocado por el período vacío. Las direcciones anteriores con índices discontinuos siguen funcionando.',
                'No se ejecutan migraciones, seeders, importaciones ni respaldos automáticos. No se crean, eliminan ni modifican registros, beneficiarios, opiniones, asignaciones, permisos, períodos ni cierres.',
                'No se activa ni se cancela el mantenimiento; se conservan los bloqueos y avisos programados. Este modo no instala otras actualizaciones pendientes del Buzón ni de usuarios conectados.',
                'Presupone las actualizaciones anteriores del servidor, incluida birth_date. No ejecuta todas las migraciones pendientes.',
                'Suba app/Http/Controllers/BeneficiaryReportController.php, app/Http/Controllers/ReportController.php y app/Support/ReportPeriod.php además de este controlador. Limpiar caché no instala el código. No sobrescriba .env ni storage ni cambie APP_KEY.',
                'Puede repetir este modo. Al finalizar recargue con Ctrl + F5, exporte un Excel y compare los números con Listados guardados. Pruebe también FUNDANA, Octubre 2026 y página 2 antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($connectedUsersOnly) {
            $results = [
                'USUARIOS CONECTADOS EN MANTENIMIENTO: se comprueban la vista, el controlador, el modelo y los archivos de actualización automática, y se reconstruyen únicamente las cachés.',
                'Corrige la desincronización que provoca Undefined variable $connectedUserList. La vista conserva los controles de mantenimiento aunque la lista no esté disponible.',
                'La lista muestra nombre, rol y última actividad en hora de Venezuela. Incluye usuarios activos con una sesión que respondió en los últimos 2 minutos, una fila por usuario aunque tenga varias pestañas o dispositivos.',
                'Se actualiza cada 15 segundos sin recargar la página. Solo los administradores pueden solicitar las identidades; los demás usuarios conservan únicamente el contador.',
                'No se ejecutan migraciones, seeders, importaciones ni respaldos automáticos. No se modifican registros, beneficiarios, opiniones, listados, usuarios, sesiones, permisos ni asignaciones.',
                'No se activa ni se cancela el mantenimiento. Se conservan bloqueos, avisos programados, períodos y cierres. No se cierran sesiones ni se envían avisos nuevos.',
                'Este modo presupone la tabla user_presences ya instalada y no aplica otras actualizaciones pendientes del Excel o del Buzón. Puede repetirse sin cambiar los datos guardados.',
                'Suba SystemMaintenanceController.php, UserPresence.php, la vista maintenance/index.blade.php, public/js/system-live-maintenance.js y public/css/system-maintenance.css además de este controlador. Limpiar caché no instala los archivos. No sobrescriba .env ni storage ni cambie APP_KEY.',
                'Al finalizar recargue con Ctrl + F5 y abra Configuración, Mantenimiento. Revise la lista y su actualización automática antes de retirar el bloqueo manualmente.',
            ];
        }
        if ($buzonFullExportOnly) {
            $results = [
                'EXPORTACIÓN COMPLETA DEL BUZÓN Y COORDINADORES: se comprueban los archivos, se ejecuta únicamente la nueva migración de asignación de exportar buzon al rol Coordinador y se reconstruyen las cachés.',
                'El Excel incluye todos los campos del formulario de cada opinión, número de opinión y listado, origen, usuario o responsable del enlace y fechas de registro y actualización. No incluye tokens, claves de envío ni datos técnicos de seguridad.',
                'Excel y PDF exportan todos los resultados filtrados, no solo la página visible. El PDF conserva su formato resumido para facilitar la lectura.',
                'Exportar sigue requiriendo ver buzon y exportar buzon. Se conservan los proyectos asignados y la visibilidad por autor y grupos activos, también en opiniones externas. No se conceden crear, editar ni eliminar.',
                'La migración concede el permiso al rol coordinator una sola vez. Los permisos de otros roles y usuarios se conservan. Si después se retira la exportación, repetir este modo no la vuelve a conceder.',
                'No se ejecutan seeders, importaciones ni otras migraciones. No se crean, eliminan, agrupan ni modifican opiniones, listados, registros o beneficiarios. No se activan ni se cancelan bloqueos, avisos, períodos o cierres.',
                'Suba BuzonDataTable.php, public/js/buzon-table.js y la nueva migración además de este controlador. No sobrescriba .env ni storage ni cambie APP_KEY. Este modo presupone el Buzón ya instalado.',
                'Al finalizar recargue con Ctrl + F5, pruebe Excel y PDF con un coordinador y revise un Excel con comentarios, teléfonos y opciones sin indicar antes de retirar el mantenimiento manualmente.',
            ];
        }
        if ($coordinatorExcelOnly) {
            $results = [
                'EXCEL COMPLETO PARA COORDINADORES: se comprueban los archivos, se ejecuta únicamente la nueva migración de permisos de consulta y exportación Excel, y se reconstruyen las cachés.',
                'El rol coordinator recibe exportar registros excel, exportar informes por servicios excel y exportar buzon, más la consulta necesaria: solo ver registros, ver detalle de registros, ver informes por servicios y ver buzon.',
                'Habilita Excel de Registros, Informe de beneficiarios, Informes generales, por indicadores, por servicios y Buzón. Registros e Informe de beneficiarios incluyen las mismas columnas personales que recibe el administrador, dentro de los registros que el coordinador ya puede consultar.',
                'Las tablas de consulta conservan su presentación actual. Los Excel respetan filtros, proyectos, grupos y exclusiones aplicables. No se concede administrar sistema ni se amplía el alcance de registros visibles. No se habilitan otros formatos de Registros ni su CSV administrativo.',
                'No se agregan permisos de creación, edición o eliminación. Los permisos de otros roles y usuarios se conservan. La migración se aplica una sola vez; repetir este modo no restablece permisos retirados posteriormente.',
                'No se ejecutan seeders, importaciones ni otras migraciones. No se modifican registros, beneficiarios, opiniones, listados ni sus datos históricos. No se activan ni se cancelan bloqueos, avisos, períodos o cierres.',
                'Suba User.php, BeneficiaryReportController.php, ReportDataTable.php, public/js/report-export.js y la nueva migración además de este controlador. Presupone las actualizaciones anteriores del servidor. No sobrescriba .env ni storage ni cambie APP_KEY.',
                'Al finalizar use Ctrl + F5 y pruebe las descargas con un coordinador. Compruebe las columnas personales, que no aparezcan registros de equipos ajenos y que retirar un permiso impida descargar antes de quitar el mantenimiento manualmente.',
            ];
        }
        if ($coordinatorExcelCoordinatesOnly) {
            $results[0] = 'EXCEL PARA COORDINADORES Y COORDENADAS LA GUAIRA/VARGAS: se comprueban los archivos y la estructura previa, se ejecuta únicamente la migración de permisos Excel de coordinadores y se reconstruyen las cachés.';
            $results[] = 'Incluye los dos grupos de cambios pendientes de commit: Excel completo para coordinadores y corrección de nombres del estado en la validación geográfica compartida.';
            $results[] = 'Lugares y las dos vías de registro de beneficiarios reconocen La Guaira y Vargas como el mismo estado. Se sigue validando el municipio y la pertenencia a Venezuela; no se aceptan ubicaciones incorrectas ni se cambian coordenadas, lugares o registros guardados.';
            $results[] = 'La corrección también funciona con respuestas del proveedor ya almacenadas en caché. La comprobación previa no consulta servicios de mapas ni utiliza datos personales.';
            $results[] = 'Suba además app/Services/ReverseGeocoder.php. No se ejecutan migraciones geográficas ni todas las migraciones pendientes. Si la migración de permisos del 3 de diciembre ya fue aplicada, se omite y no se vuelven a conceder permisos retirados después.';
            $results[] = 'Después de Ctrl + F5 pruebe guardar Vía Eterna. Segundo de Jabillos desde Lugares y registrar un beneficiario con ese lugar. Compruebe los Excel con un coordinador antes de retirar el mantenimiento manualmente.';
        }
        $exitCode = 1;

        try {
            foreach ($commands as $command) {
                $exitCode = Artisan::call($command['name'], $command['parameters']);
                $results[] = strtoupper($command['name'])." (código {$exitCode}):";
                $results[] = trim(Artisan::output()) ?: 'Comando ejecutado sin mensajes.';

                if ($exitCode !== 0) {
                    $results[] = 'Proceso detenido porque el comando anterior no terminó correctamente.';
                    break;
                }
            }

            if ($exitCode === 0 && $buzonRecordsExcelOnly
                && ! \Spatie\Permission\Models\Permission::where('guard_name', 'web')->where('name', 'exportar buzon')->exists()) {
                $results[] = 'No se encontró el permiso exportar buzon después de la migración. Revise el historial de migraciones; no se recrearon permisos automáticamente.';
                $exitCode = 1;
            }
            if ($exitCode === 0 && $summaryProjectCodesOnly
                && (! \Illuminate\Support\Facades\Schema::hasIndex('summary_indicators', 'summary_indicators_project_code_unique', 'unique')
                    || \Illuminate\Support\Facades\Schema::hasIndex('summary_indicators', 'summary_indicators_code_unique'))) {
                $results[] = 'No se confirmó el índice único por proyecto. Revise el historial de migraciones antes de crear nuevos resúmenes; no se modificaron sus datos automáticamente.';
                $exitCode = 1;
            }
            if ($exitCode === 0 && $buzonAgeGroupOnly && ! \Illuminate\Support\Facades\Schema::hasColumn('buzon_entries', 'age_group')) {
                $results[] = 'No se confirmó la columna age_group. Revise la migración antes de registrar nuevas opiniones.';
                $exitCode = 1;
            }
            if ($exitCode === 0 && $projectIndicatorExclusionOnly
                && ! \Illuminate\Support\Facades\Schema::hasColumn('indicador_proyecto', 'excluir_reporte_beneficiarios')) {
                $results[] = 'No se confirmó la exclusión por proyecto. Revise la migración antes de cambiar esta configuración.';
                $exitCode = 1;
            }
            if ($exitCode === 0 && class_exists(PermissionRegistrar::class)) {
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                $results[] = 'PERMISSION CACHE: caché de roles y permisos limpiada correctamente.';
            }

            return response(
                '<pre>'.e(implode("\n\n", $results)).'</pre>',
                $exitCode === 0 ? 200 : 500,
            )->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            return response('<pre>ERROR: '.e($exception->getMessage()).'</pre>', 500)->header('Cache-Control', 'no-store');
        }
    }

    protected function laGuairaCoordinatesMarkers(): array
    {
        return [
            'app/Services/ReverseGeocoder.php' => ['function stateNameMatches(', "'vargas' => 'la guaira'"],
            'app/Http/Controllers/PlaceNameController.php' => ['matchesAdministrativeLocation('],
            'app/Http/Requests/StoreBeneficiaryEntryRequest.php' => ['matchesAdministrativeLocation('],
            'app/Http/Requests/StoreReportRequest.php' => ['matchesAdministrativeLocation('],
        ];
    }

    protected function laGuairaCoordinatesRuntimeAvailable(): bool
    {
        $geocoder = new \App\Services\ReverseGeocoder;
        $address = ['country_code' => 've', 'state' => 'Vargas',
            'municipality' => 'Parroquia Catia La Mar', 'county' => 'Municipio Vargas'];

        return $geocoder->matchesAdministrativeLocation($address, 'La Guaira', 'Vargas') === true
            && $geocoder->matchesAdministrativeLocation(array_replace($address, ['state' => 'La Guaira']), 'Vargas', 'Vargas') === true
            && $geocoder->matchesAdministrativeLocation($address, 'La Guaira', 'Libertador') === false
            && $geocoder->matchesAdministrativeLocation($address, 'La Guaira', 'La Guaira') === false
            && $geocoder->matchesAdministrativeLocation($address, 'Miranda', 'Vargas') === false
            && $geocoder->isInVenezuela($address)
            && ! $geocoder->isInVenezuela(array_replace($address, ['country_code' => 'co']));
    }

    protected function coordinatorExcelFiles(): array
    {
        return array_merge(['app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php', 'routes/web.php',
            'database/migrations/2026_12_03_120000_enable_coordinator_excel_exports.php',
            'app/Http/Controllers/GeneralReportController.php', 'app/Http/Controllers/IndicatorReportController.php',
            'app/Http/Controllers/ServicioProgramadoController.php', 'app/Services/BuzonDataTable.php',
            'app/Services/ReportSummaryExcelExport.php', 'app/Services/ProgrammedServicesExcelExport.php'], array_keys($this->coordinatorExcelMarkers()));
    }

    protected function coordinatorExcelMarkers(): array
    {
        return ['app/Models/User.php' => ['function canExportBeneficiaryPersonalData(', "can('exportar registros excel')"],
            'app/Http/Controllers/BeneficiaryReportController.php' => ['canExportBeneficiaryPersonalData()', 'beneficiaries.birth_date'],
            'app/Services/ReportDataTable.php' => ['canExportBeneficiaryPersonalData()', 'export_columns', 'function excelColumns('],
            'public/js/report-export.js' => ['payload.export_columns', 'data.headerStructure']];
    }

    protected function buzonFullExportFiles(): array
    {
        return array_merge(['app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php',
            'database/migrations/2026_12_02_120000_grant_buzon_export_to_coordinators.php',
            'resources/views/buzon/partials/entries.blade.php', 'public/vendor/datatables/jszip.min.js',
            'public/vendor/datatables/pdfmake.min.js', 'public/vendor/datatables/vfs_fonts.js', 'public/vendor/datatables/buttons.html5.min.js'],
            array_keys($this->buzonFullExportMarkers()));
    }

    protected function buzonFullExportMarkers(): array
    {
        return ['app/Services/BuzonDataTable.php' => ['EXCEL_COLUMNS', 'export_columns', "'phone' =>", "'comment' =>", "'improvement' =>"],
            'public/js/buzon-table.js' => ['payload.export_columns', 'data.headerStructure', 'safeCell(row[column.key])']];
    }

    protected function connectedUsersFiles(): array
    {
        return array_merge(['app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php'],
            array_keys($this->connectedUsersMarkers()));
    }

    protected function connectedUsersMarkers(): array
    {
        return [
            'app/Http/Controllers/SystemMaintenanceController.php' => ['UserPresence::connectedUserList()', "'connectedUserList' =>", "'connected_user_list'", 'abort_if($includeUsers && ! $request->user()->isAdministrator(), 403)'],
            'app/Models/UserPresence.php' => ['function connectedUserList(', 'MAX(last_seen_at)'],
            'resources/views/maintenance/index.blade.php' => ['data-connected-users-list', '($connectedUserList ?? null) === null', '($connectedUsers ?? null) === null'],
            'public/js/system-live-maintenance.js' => ['include_connected_users: true', 'connectedList.replaceChildren(fragment)', 'time.textContent = value'],
            'public/css/system-maintenance.css' => ['.maintenance-users-table'],
            'resources/views/layouts/app.blade.php' => ['js/system-live-maintenance.js'],
        ];
    }

    protected function connectedUsersRuntimeAvailable(): bool
    {
        return is_callable([\App\Models\UserPresence::class, 'connectedUserList'])
            && \Illuminate\Support\Facades\Schema::hasColumns('user_presences', ['session_hash', 'user_id', 'last_seen_at'])
            && \Illuminate\Support\Facades\Schema::hasColumns('users', ['id', 'name', 'role', 'is_active']);
    }

    protected function listNumberExcelFiles(): array
    {
        return array_merge($this->periodPaginationFiles(), array_keys($this->listNumberExcelMarkers()));
    }

    protected function listNumberExcelMarkers(): array
    {
        return ['app/Http/Controllers/BeneficiaryReportController.php' => [
            'Número de listado', 'export_reports.id as report_id', '$values[] = $beneficiary->report_id;',
            '0, 15, $listingColumnIndex',
        ]];
    }

    protected function listNumberExcelRuntimeAvailable(): bool
    {
        return class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)
            && class_exists(\PhpOffice\PhpSpreadsheet\Writer\Xlsx::class)
            && \Illuminate\Support\Facades\Schema::hasColumns('beneficiaries', ['id', 'report_id', 'birth_date'])
            && \Illuminate\Support\Facades\Schema::hasColumn('reports', 'id');
    }

    protected function periodPaginationFiles(): array
    {
        return ['app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php',
            'app/Support/ReportPeriod.php', 'app/Http/Controllers/ReportController.php', 'resources/views/reports/lists.blade.php'];
    }

    protected function periodPaginationRuntimeAvailable(): bool
    {
        $rules = ['reporting_period' => \App\Support\ReportPeriod::rules()];
        return \Illuminate\Support\Facades\Validator::make(['reporting_period' => [1 => '2026-10']], $rules)->passes()
            && \Illuminate\Support\Facades\Validator::make(['reporting_period' => ['invalid' => '2026-10']], $rules)->fails()
            && \Illuminate\Support\Facades\Validator::make(['reporting_period' => ['2026-13']], $rules)->fails();
    }

    protected function projectIndicatorExclusionFiles(): array
    {
        return array_values(array_unique(array_merge([
            'database/migrations/2026_11_26_120000_scope_beneficiary_exclusion_to_project_indicators.php',
            'app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php',
            'app/Models/Proyecto.php', 'app/Http/Controllers/IndicadorController.php',
            'resources/views/indicadores/form.blade.php', 'public/css/buzon-feedback.css',
            'resources/views/buzon/partials/demographic-radios.blade.php',
        ], array_keys($this->projectIndicatorExclusionMarkers()))));
    }

    protected function projectIndicatorExclusionMarkers(): array
    {
        return [
            'app/Models/Indicador.php' => ['protected $fillable', 'withPivot'],
            'app/Models/IndicadorProyecto.php' => ['excluir_reporte_beneficiarios'],
            'app/Http/Controllers/IndicadorProyectoController.php' => ['excluir_reporte_beneficiarios'],
            'app/Http/Controllers/BeneficiaryReportController.php' => ["whereDoesntHave('indicadorProyecto',", 'after_or_equal:from', 'after_or_equal:included_from'],
            'app/Http/Controllers/DashboardController.php' => ["whereDoesntHave('indicadorProyecto',"],
            'app/Http/Controllers/GeneralReportController.php' => ['after_or_equal:attention_from', 'after_or_equal:registered_from'],
            'resources/views/proyectos/indicadores/edit.blade.php' => ['excluir_reporte_beneficiarios', 'No afecta al mismo indicador en otros proyectos.'],
            'resources/views/beneficiaries/summary.blade.php' => ['data-date-allow-equal="1"'],
            'resources/views/general-reports/partials/filters-and-summary.blade.php' => ['data-date-allow-equal="1"'],
            'public/js/report-period-dates.js' => ['dateAllowEqual'],
            'resources/views/buzon/form.blade.php' => ["'fieldName' => 'age_group'"],
            'resources/views/buzon/public/form.blade.php' => ["'fieldName' => 'age_group'"],
        ];
    }

    protected function projectIndicatorExclusionRuntimeAvailable(): bool
    {
        if (! (new \App\Models\IndicadorProyecto)->isFillable('excluir_reporte_beneficiarios')
            || (new \App\Models\Indicador)->isFillable('excluir_reporte_beneficiarios')
            || ((new \App\Models\IndicadorProyecto)->getCasts()['excluir_reporte_beneficiarios'] ?? null) !== 'boolean') return false;
        foreach (['resources/views/buzon/form.blade.php', 'resources/views/buzon/public/form.blade.php'] as $file) {
            $contents = file_get_contents(base_path($file));
            $group = strpos($contents, "'fieldName' => 'age_group'");
            $feedback = strpos($contents, "'buzon.partials.feedback-type'");
            if ($group === false || $feedback === false || $group > $feedback) return false;
        }
        return true;
    }

    protected function buzonAgeGroupFiles(): array
    {
        return [
            'database/migrations/2026_11_25_120000_add_age_group_to_buzon_entries.php',
            'app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/maintenance.php',
            'app/Models/BuzonEntry.php', 'app/Http/Requests/SaveBuzonEntryRequest.php',
            'app/Http/Requests/SavePublicBuzonEntryRequest.php', 'app/Http/Controllers/BuzonController.php',
            'app/Http/Controllers/PublicBuzonController.php', 'app/Services/BuzonDataTable.php',
            'resources/views/buzon/form.blade.php', 'resources/views/buzon/public/form.blade.php',
            'resources/views/buzon/partials/entries.blade.php', 'resources/views/buzon/partials/demographic-radios.blade.php',
            'resources/views/buzon/lists/partials/entries.blade.php', 'public/js/buzon-table.js',
            'app/Services/BuzonListsDataTable.php', 'resources/views/buzon/lists/index.blade.php',
            'resources/views/buzon/lists/partials/actions.blade.php', 'public/js/buzon-lists-table.js',
            'public/css/buzon.css', 'public/vendor/datatables/dataTables.min.js',
            'public/vendor/datatables/dataTables.dataTables.min.css', 'public/vendor/datatables/dataTables.responsive.min.js',
            'public/vendor/datatables/responsive.dataTables.min.css',
            'resources/views/reports/create.blade.php', 'public/js/beneficiary-birth-date-input.js',
            'public/js/beneficiary-id-autofill.js',
        ];
    }

    protected function buzonRecordsExcelFiles(): array
    {
        return array_values(array_unique(array_merge([
            'database/migrations/2026_11_23_120000_add_buzon_export_permission.php',
            'app/Http/Controllers/TemporaryMaintenanceController.php', 'routes/web.php', 'routes/maintenance.php',
            'app/Http/Controllers/PermissionController.php', 'app/Http/Controllers/AuditLogController.php',
            'app/Http/Controllers/ReportController.php', 'app/Http/Controllers/BeneficiaryReportController.php',
            'app/Http/Controllers/BuzonController.php', 'app/Services/BuzonDataTable.php',
            'app/Services/BuzonListsDataTable.php', 'resources/views/buzon/lists/index.blade.php',
            'resources/views/buzon/lists/partials/actions.blade.php', 'public/js/buzon-lists-table.js',
            'app/Services/ReportDeletionAudit.php', 'app/Services/ReportContinuation.php',
            'app/Http/Middleware/RecordAuditLog.php', 'app/Http/Middleware/PrivateBuzonResponse.php',
            'app/Http/Middleware/ReportPeriodTransaction.php', 'app/Models/AuditLog.php', 'app/Models/Beneficiary.php',
            'app/Models/BuzonEntry.php', 'app/Models/BuzonList.php', 'app/Models/User.php',
            'resources/views/layouts/app.blade.php', 'resources/views/reports/index.blade.php',
            'resources/views/reports/lists.blade.php', 'resources/views/reports/create.blade.php',
            'resources/views/reports/show.blade.php', 'resources/views/audit-logs/index.blade.php',
            'resources/views/buzon/index.blade.php', 'resources/views/buzon/public/index.blade.php',
            'resources/views/buzon/partials/public-link.blade.php', 'resources/views/buzon/partials/entries.blade.php',
            'resources/views/buzon/partials/entry-actions.blade.php', 'resources/views/buzon/partials/delete-button.blade.php',
            'public/js/report-deletion.js', 'public/js/buzon-table.js', 'public/js/buzon.js',
            'public/js/beneficiary-birth-date-input.js',
            'public/js/buzon-share-project.js', 'public/js/buzon-public-link.js',
            'public/js/record-project-filter.js', 'public/js/record-state-filter.js',
            'public/js/navigation-disclosure.js', 'public/js/period-filter.js', 'public/js/summary-indicator-filter.js',
            'public/css/buzon.css', 'public/css/audit-log.css', 'public/css/report-datatable.css',
            'public/assets/images/asonacop/logo.png',
            'public/vendor/qrcodegen/qrcodegen.js', 'app/Support/PublicBuzonLink.php', 'app/Support/DonorLogo.php',
            'app/Http/Controllers/PublicBuzonController.php', 'app/Http/Controllers/DonorLogoController.php',
            'resources/views/reports/partials/period-filter.blade.php',
            'resources/views/reports/partials/summary-indicator-filter.blade.php',
        ], array_map(fn ($file) => 'public/vendor/datatables/'.$file, [
            'dataTables.min.js', 'dataTables.dataTables.min.css', 'dataTables.buttons.min.js', 'buttons.html5.min.js',
            'buttons.dataTables.min.css', 'dataTables.responsive.min.js', 'responsive.dataTables.min.css',
            'jszip.min.js', 'pdfmake.min.js', 'vfs_fonts.js',
        ]))));
    }

    protected function buzonRecordsExcelMarkers(): array
    {
        return [
            'app/Http/Controllers/BuzonController.php' => ['public function publicIndex', "where('submitted_via_public_link', true)"],
            'app/Services/BuzonDataTable.php' => ['exportar buzon', 'manageableBy', 'export_type'],
            'app/Http/Controllers/PermissionController.php' => ['exportar buzon'],
            'app/Http/Controllers/ReportController.php' => ['public function lists', 'ReportDeletionAudit::class'],
            'app/Services/ReportDeletionAudit.php' => ['deletion_reason', 'national_id', 'transactionLevel'],
            'app/Http/Middleware/RecordAuditLog.php' => ['ReportDeletionAudit::REQUEST_ATTRIBUTE'],
            'app/Models/AuditLog.php' => ['public function deletionDetails'],
            'app/Http/Controllers/AuditLogController.php' => ['deletionDetails', 'deletion_reason'],
            'app/Http/Controllers/BeneficiaryReportController.php' => ['Nombre y apellido', 'Fecha de nacimiento', 'beneficiaries.birth_date', 'includePersonalData'],
            'resources/views/reports/index.blade.php' => ['reports.lists'],
            'resources/views/reports/lists.blade.php' => ['Ver listado', 'reports.show'],
            'resources/views/reports/create.blade.php' => ['report-deletion.js', 'deletion_reason'],
            'resources/views/reports/show.blade.php' => ['report-deletion.js', 'deletion_reason'],
            'resources/views/audit-logs/index.blade.php' => ['detail.eliminacion', 'Motivo de eliminación', 'person.national_id'],
            'resources/views/layouts/app.blade.php' => ['sidebarBuzon', 'buzon.public.index'],
            'resources/views/buzon/index.blade.php' => ['buzon.partials.entries'],
            'resources/views/buzon/public/index.blade.php' => ['buzon.partials.entries', 'buzon.partials.public-link'],
            'resources/views/buzon/partials/entries.blade.php' => ['buzon-table.js', 'data-url'],
            'resources/views/buzon/partials/public-link.blade.php' => ['data-asonacop-logo', 'data-project-logo', 'qrcodegen.js'],
            'public/js/buzon-table.js' => ['serverSide: true', 'excelHtml5', 'pdfHtml5', 'export_type'],
            'public/js/report-deletion.js' => ['Motivo de eliminación', 'requestReason'],
            'routes/web.php' => ["name('public.index')", "name('reports.lists')"],
        ];
    }

    protected function buzonRecordsExcelRuntimeAvailable(): bool
    {
        if (! $this->groupAuthorScopesAvailable() || ! $this->buzonPublicRuntimeAvailable()) return false;
        foreach ([
            \App\Http\Controllers\ReportController::class => ['lists', 'destroy', 'destroyBeneficiary'],
            \App\Services\ReportDeletionAudit::class => ['reason', 'record'],
            \App\Models\AuditLog::class => ['deletionDetails'],
            \App\Services\BuzonDataTable::class => ['response'],
            \App\Services\ReportContinuation::class => ['allows'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                if (! method_exists($class, $method) || ! (new \ReflectionMethod($class, $method))->isPublic()) return false;
            }
        }
        return true;
    }

    protected function buzonRecordsExcelPrerequisitesAvailable(): bool
    {
        if (! $this->buzonPublicPrerequisitesAvailable()) return false;
        foreach ([
            'beneficiaries' => ['report_id', 'full_name', 'national_id', 'birth_date'],
            'reports' => ['reporting_period', 'proyecto_id', 'indicador_proyecto_id'],
            'audit_logs' => ['request_payload', 'user_id', 'user_name', 'route_name', 'status_code'],
            'buzon_entries' => ['submitted_via_public_link', 'public_recipient_id', 'public_submission_key'],
            'donantes' => ['logo_path'], 'user_groups' => ['is_active', 'allow_member_editing'],
        ] as $table => $columns) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)
                || ! \Illuminate\Support\Facades\Schema::hasColumns($table, $columns)) return false;
        }
        return true;
    }

    protected function buzonPublicRuntimeAvailable(): bool
    {
        foreach ([
            \App\Http\Controllers\BuzonController::class => ['publicIndex'],
            \App\Http\Controllers\PublicBuzonController::class => ['show', 'store'],
            \App\Http\Controllers\DonorLogoController::class => ['show'],
            \App\Http\Requests\SavePublicBuzonEntryRequest::class => ['authorize', 'rules'],
            \App\Http\Middleware\PublicBuzonAccess::class => ['handle'],
            \App\Models\BuzonEntry::class => ['publicRecipient', 'scopeVisibleTo', 'scopeManageableBy'],
            \App\Support\PublicBuzonLink::class => ['code', 'available', 'url'],
            \App\Support\DonorLogo::class => ['validPath', 'store', 'url', 'delete'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                if (! method_exists($class, $method) || ! (new \ReflectionMethod($class, $method))->isPublic()) return false;
            }
        }
        return (\App\Models\BuzonEntry::FEEDBACK_TYPES['request'] ?? null) === 'Solicitud';
    }

    protected function buzonPublicPrerequisitesAvailable(): bool
    {
        foreach ([
            'buzon_entries' => ['proyecto_id', 'created_by', 'buzon_list_id'],
            'buzon_lists' => ['proyecto_id', 'created_by'],
            'donantes' => ['nombre'], 'proyectos' => ['donante_id'],
            'users' => ['is_active'], 'permissions' => ['name', 'guard_name'],
        ] as $table => $columns) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)
                || ! \Illuminate\Support\Facades\Schema::hasColumns($table, $columns)) return false;
        }
        return \Spatie\Permission\Models\Permission::where('guard_name', 'web')->whereIn('name', [
            'ver buzon', 'crear buzon', 'editar buzon', 'eliminar buzon',
        ])->count() === 4;
    }

    protected function groupAuthorScopesAvailable(): bool
    {
        foreach (['visibleGroupUserIds', 'editableGroupUserIds'] as $method) {
            if (! method_exists(\App\Models\User::class, $method)
                || ! (new \ReflectionMethod(\App\Models\User::class, $method))->isPublic()) {
                return false;
            }
        }

        return true;
    }

    protected function deploymentFileExists(string $path): bool
    {
        return is_file(base_path($path))
            || (str_starts_with($path, 'public/') && is_file(public_path(substr($path, 7))));
    }

    protected function buzonListsRuntimeAvailable(): bool
    {
        foreach ([
            \App\Http\Controllers\BuzonController::class => ['lists', 'showList'],
            \App\Models\BuzonList::class => ['entries', 'scopeVisibleTo', 'scopeAppendableBy'],
            \App\Models\BuzonEntry::class => ['listing'],
            \App\Models\Proyecto::class => ['buzonLists'],
            \App\Support\PeriodClosingNotice::class => ['current'],
        ] as $class => $methods) {
            foreach ($methods as $method) {
                if (! method_exists($class, $method) || ! (new \ReflectionMethod($class, $method))->isPublic()) return false;
            }
        }

        return true;
    }

    protected function deploymentFileContains(string $path, string $marker): bool
    {
        $file = base_path($path);
        if (! is_file($file) && str_starts_with($path, 'public/')) $file = public_path(substr($path, 7));
        return is_file($file) && str_contains((string) file_get_contents($file), $marker);
    }

    protected function maintenanceToken(): string
    {
        $environmentFile = base_path('.env');
        $contents = is_file($environmentFile) ? (string) file_get_contents($environmentFile) : '';

        if (preg_match('/^SERVER_MAINTENANCE_TOKEN=(.*)$/m', $contents, $matches) !== 1) {
            return '';
        }

        return trim($matches[1], " \t\n\r\0\x0B\"'");
    }
}
