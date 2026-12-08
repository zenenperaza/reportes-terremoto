<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Donante;
use App\Models\Indicador;
use App\Models\IndicadorProyecto;
use App\Models\Municipality;
use App\Models\Parish;
use App\Models\Proyecto;
use App\Models\Report;
use App\Models\Sector;
use App\Models\SectorProyecto;
use App\Models\State;
use App\Models\SummaryIndicator;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BeneficiaryExcelExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_separates_project_code_and_sector_and_includes_activity_location_details(): void
    {
        $administrator = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $state = State::create(['code' => 'VE24', 'name' => 'La Guaira']);
        $municipality = Municipality::create(['state_id' => $state->id, 'code' => 'VE2401', 'name' => 'Vargas']);
        $parish = Parish::create(['municipality_id' => $municipality->id, 'code' => 'VE240101', 'name' => 'Caraballeda']);
        $sector = Sector::create(['codigo' => 'CP', 'name' => 'Protección', 'slug' => 'proteccion', 'sort_order' => 1]);
        $activity = Activity::create(['sector_id' => $sector->id, 'code' => 'ACT-01', 'title' => 'Atención', 'sort_order' => 1]);
        $donor = Donante::create(['nombre' => 'UNICEF', 'estatus' => true]);
        $project = Proyecto::create(['donante_id' => $donor->id, 'codigo' => 'PROY-01', 'descripcion' => 'Proyecto de prueba', 'estatus' => true]);
        $sectorAssignment = SectorProyecto::create(['proyecto_id' => $project->id, 'sector_id' => $sector->id]);
        $indicator = Indicador::create([
            'codigo' => 'GCLPR/SCA12/IC1/IE1',
            'nombre_corto' => 'NNA en actividades grupales',
            'descripcion' => 'NNA - Número de personas atendidas',
            'unidad_conteo' => 'Personas',
            'espacio_coordinacion' => 'NNA',
            'edad_desde' => 0,
            'edad_hasta' => 17,
        ]);
        $indicatorAssignment = IndicadorProyecto::create([
            'proyecto_id' => $project->id,
            'sector_proyecto_id' => $sectorAssignment->id,
            'indicador_id' => $indicator->id,
            'estatus' => true,
        ]);
        $report = Report::create([
            'reporting_period' => '2026-10',
            'user_id' => $administrator->id,
            'proyecto_id' => $project->id,
            'indicador_proyecto_id' => $indicatorAssignment->id,
            'report_date' => '2026-09-15',
            'reporter_first_name' => 'Administrador',
            'reporter_last_name' => 'ASONACOP',
            'reporter_email' => $administrator->email,
            'organization' => 'ASONACOP',
            'state_id' => $state->id,
            'municipality_id' => $municipality->id,
            'parish_id' => $parish->id,
            'installation_type' => 'Comunidad / Espacio Comunitario',
            'place_name' => 'Centro comunitario',
            'activity_details' => 'Entrega de kits y orientación',
            'sector_id' => $sector->id,
            'activity_id' => $activity->id,
            'recurrence_status' => 'nuevo',
            'total_beneficiaries' => 1,
            'beneficiary_breakdown' => [],
        ]);
        $report->beneficiaries()->create([
            'has_informed_consent' => true,
            'age' => 12,
            'sex' => 'Mujer',
            'disability' => 'Ninguna',
            'ethnicity' => 'Ninguna',
            'pregnant_lactating' => 'N/A',
            'is_recurrent' => false,
            'national_id' => '001234567',
        ]);

        $summary = SummaryIndicator::create(['proyecto_id' => $project->id, 'code' => '00015', 'name' => 'Resumen de prueba', 'is_active' => true]);
        $summary->assignments()->attach($indicatorAssignment);
        $response = $this->actingAs($administrator)->get(route('beneficiaries.export', ['reported' => '']));
        $response->assertOk()->assertDownload();

        $path = tempnam(sys_get_temp_dir(), 'beneficiary-indicator-export-');
        try {
            file_put_contents($path, $response->streamedContent());
            $worksheet = IOFactory::load($path)->getActiveSheet();

            $this->assertSame('Nombre específico del lugar', $worksheet->getCell('F1')->getValue());
            $this->assertSame('Código del proyecto', $worksheet->getCell('I1')->getValue());
            $this->assertSame('Sector programático', $worksheet->getCell('J1')->getValue());
            $this->assertSame('Código del indicador', $worksheet->getCell('K1')->getValue());
            $this->assertSame('Indicador a reportar', $worksheet->getCell('M1')->getValue());
            $this->assertSame('Detalles adicionales de la actividad', $worksheet->getCell('N1')->getValue());
            $this->assertSame('Centro comunitario', $worksheet->getCell('F2')->getValue());
            $this->assertSame('PROY-01', $worksheet->getCell('I2')->getValue());
            $this->assertSame('Protección', $worksheet->getCell('J2')->getValue());
            $this->assertSame('GCLPR/SCA12/IC1/IE1', $worksheet->getCell('K2')->getValue());
            $this->assertSame('NNA - Número de personas atendidas', $worksheet->getCell('M2')->getValue());
            $this->assertSame('Entrega de kits y orientación', $worksheet->getCell('N2')->getValue());
            $this->assertSame('Período', $worksheet->getCell('Y1')->getValue());
            $this->assertSame('Octubre 2026', $worksheet->getCell('Y2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $worksheet->getCell('Y2')->getDataType());
            $this->assertSame('A1:AF1', $worksheet->getAutoFilter()->getRange());
            $this->assertSame('Número de listado', $worksheet->getCell('AC1')->getValue());
            $this->assertSame($report->id, $worksheet->getCell('AC2')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $worksheet->getCell('AC2')->getDataType());
            $this->assertSame('Código del Indicador Resumen', $worksheet->getCell('L1')->getValue());
            $this->assertSame('00015', $worksheet->getCell('L2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $worksheet->getCell('L2')->getDataType());
            $this->assertSame('@', $worksheet->getStyle('L2')->getNumberFormat()->getFormatCode());
            $this->assertEquals(30, $worksheet->getColumnDimension('L')->getWidth());
            $this->assertSame(12, $worksheet->getCell('P2')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $worksheet->getCell('P2')->getDataType());
            $this->assertSame('Mujer', $worksheet->getCell('Q2')->getValue());
            foreach (['AD' => ['Código de estado', 'VE24'], 'AE' => ['Código de municipio', 'VE2401'], 'AF' => ['Código de parroquia', 'VE240101']] as $column => [$header, $value]) {
                $this->assertSame($header, $worksheet->getCell($column.'1')->getValue());
                $this->assertSame($value, $worksheet->getCell($column.'2')->getValue());
                $this->assertSame(DataType::TYPE_STRING, $worksheet->getCell($column.'2')->getDataType());
                $this->assertSame('@', $worksheet->getStyle($column.'2')->getNumberFormat()->getFormatCode());
                $this->assertSame($worksheet->getStyle('Y1')->getFill()->getStartColor()->getARGB(),
                    $worksheet->getStyle($column.'1')->getFill()->getStartColor()->getARGB());
            }
            $this->assertSame('Cédula', $worksheet->getCell('Z1')->getValue());
            $this->assertSame('001234567', $worksheet->getCell('Z2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $worksheet->getCell('Z2')->getDataType());
            $this->assertSame('@', $worksheet->getStyle('Z2')->getNumberFormat()->getFormatCode());
            $this->assertEquals(20, $worksheet->getColumnDimension('Z')->getWidth());
            $this->assertSame($worksheet->getStyle('Y1')->getFill()->getStartColor()->getARGB(),
                $worksheet->getStyle('Z1')->getFill()->getStartColor()->getARGB());
            $this->assertSame('A2', $worksheet->getFreezePane());
            $this->assertEquals(24, $worksheet->getColumnDimension('Y')->getWidth());
            $this->assertSame($worksheet->getStyle('W1')->getFill()->getStartColor()->getARGB(),
                $worksheet->getStyle('Y1')->getFill()->getStartColor()->getARGB());
            $this->assertSame('dd/mm/yyyy', $worksheet->getStyle('O2')->getNumberFormat()->getFormatCode());
            $this->assertSame('15/09/2026', $worksheet->getCell('O2')->getFormattedValue());
            $this->assertSame('dd/mm/yyyy', $worksheet->getStyle('V2')->getNumberFormat()->getFormatCode());
            $this->assertSame('dd/mm/yyyy hh:mm', $worksheet->getStyle('W2')->getNumberFormat()->getFormatCode());
        } finally {
            @unlink($path);
        }
    }

    public function test_export_shows_each_record_period_and_preserves_single_multiple_and_unassigned_filters(): void
    {
        $administrator = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $state = State::create(['code' => 'VE24', 'name' => 'La Guaira']);
        $municipality = Municipality::create(['state_id' => $state->id, 'code' => 'VE2401', 'name' => 'Vargas']);
        $parish = Parish::create(['municipality_id' => $municipality->id, 'code' => 'VE240101', 'name' => 'Caraballeda']);
        $sector = Sector::create(['codigo' => 'CP', 'name' => 'Protección', 'slug' => 'proteccion', 'sort_order' => 1]);
        $activity = Activity::create(['sector_id' => $sector->id, 'code' => 'ACT-01', 'title' => 'Atención', 'sort_order' => 1]);
        $expected = [];
        $nationalIds = [];
        foreach (['2026-09' => 'Septiembre 2026', '2026-10' => 'Octubre 2026', 'unassigned' => 'Sin período asignado'] as $period => $label) {
            $report = Report::create([
                'reporting_period' => $period === 'unassigned' ? null : $period,
                'user_id' => $administrator->id, 'report_date' => '2026-09-15',
                'reporter_first_name' => 'Administrador', 'reporter_last_name' => 'ASONACOP',
                'reporter_email' => $administrator->email, 'organization' => 'ASONACOP',
                'state_id' => $state->id, 'municipality_id' => $municipality->id, 'parish_id' => $parish->id,
                'installation_type' => 'Comunidad / Espacio Comunitario', 'place_name' => 'Centro comunitario',
                'sector_id' => $sector->id, 'activity_id' => $activity->id,
                'recurrence_status' => 'nuevo', 'total_beneficiaries' => 1, 'beneficiary_breakdown' => [],
            ]);
            $beneficiary = $report->beneficiaries()->create([
                'has_informed_consent' => true, 'age' => 12, 'sex' => 'Mujer', 'disability' => 'Ninguna',
                'ethnicity' => 'Ninguna', 'pregnant_lactating' => 'N/A', 'is_recurrent' => false,
                'national_id' => 'DOC-'.$period,
            ]);
            $expected[$period] = [$beneficiary->id => $label];
            $nationalIds[$beneficiary->id] = 'DOC-'.$period;
        }

        $this->actingAs($administrator);
        foreach ([
            ['', $expected['2026-09'] + $expected['2026-10'] + $expected['unassigned']],
            ['2026-10', $expected['2026-10']],
            [['2026-09', '2026-10'], $expected['2026-09'] + $expected['2026-10']],
            [['2026-10', 'unassigned'], $expected['2026-10'] + $expected['unassigned']],
            ['unassigned', $expected['unassigned']],
            ['2026-08', []],
        ] as [$filter, $expectedRows]) {
            $worksheet = $this->exportWorksheet(['reporting_period' => $filter, 'reported' => '']);
            $this->assertSame('Período', $worksheet->getCell('Y1')->getValue());
            $rows = [];
            for ($row = 2; $row <= $worksheet->getHighestDataRow(); $row++) {
                $id = $worksheet->getCell('A'.$row)->getValue();
                if ($id !== null) {
                    $rows[(int) $id] = $worksheet->getCell('Y'.$row)->getValue();
                    $this->assertSame($nationalIds[(int) $id], $worksheet->getCell('Z'.$row)->getValue());
                }
            }
            ksort($rows);
            ksort($expectedRows);
            $this->assertSame($expectedRows, $rows);
        }
    }

    private function reportWithNationalIds(User $owner): Report
    {
        $state = State::firstOrCreate(['code' => 'TEST'], ['name' => 'Estado de prueba']);
        $municipality = Municipality::firstOrCreate(['code' => 'TEST01'], ['state_id' => $state->id, 'name' => 'Municipio']);
        $parish = Parish::firstOrCreate(['code' => 'TEST0101'], ['municipality_id' => $municipality->id, 'name' => 'Parroquia']);
        $sector = Sector::firstOrCreate(['slug' => 'test-export'], ['name' => 'Sector', 'sort_order' => 1]);
        $activity = Activity::firstOrCreate(['code' => 'TEST-EXPORT'], ['sector_id' => $sector->id, 'title' => 'Actividad', 'sort_order' => 1]);
        $report = Report::create(['user_id' => $owner->id, 'reporting_period' => '2026-10', 'report_date' => '2026-09-15',
            'reporter_first_name' => 'Prueba', 'reporter_last_name' => 'Exportación', 'reporter_email' => $owner->email, 'organization' => 'ASONACOP',
            'state_id' => $state->id, 'municipality_id' => $municipality->id, 'parish_id' => $parish->id,
            'installation_type' => 'Comunidad / Espacio Comunitario', 'place_name' => 'Lugar de prueba',
            'sector_id' => $sector->id, 'activity_id' => $activity->id, 'recurrence_status' => 'nuevo',
            'total_beneficiaries' => 3, 'beneficiary_breakdown' => []]);
        foreach (['000987654', null, '=1+1'] as $nationalId) {
            $report->beneficiaries()->create(['has_informed_consent' => true, 'age' => 12, 'sex' => 'Mujer',
                'national_id' => $nationalId, 'disability' => 'Ninguna', 'ethnicity' => 'Ninguna', 'pregnant_lactating' => 'N/A', 'is_recurrent' => false]);
        }
        return $report;
    }

    public function test_admin_national_ids_preserve_leading_zeros_handle_missing_ids_and_never_become_formulas(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = $this->reportWithNationalIds($admin);
        $this->actingAs($admin);
        $sheet = $this->exportWorksheet(['reported' => '']);
        $this->assertSame('AF', $sheet->getHighestDataColumn());
        $this->assertSame('', (string) $sheet->getCell('L2')->getValue());
        $this->assertSame('000987654', $sheet->getCell('Z2')->getValue());
        $this->assertSame('', (string) $sheet->getCell('Z3')->getValue());
        $this->assertSame("'=1+1", $sheet->getCell('Z4')->getValue());
        foreach ([2, 4] as $row) $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('Z'.$row)->getDataType());
        $this->assertSame('@', $sheet->getStyle('Z3')->getNumberFormat()->getFormatCode());
        $this->assertSame(3, $report->beneficiaries()->count());
        $this->assertDatabaseCount('reports', 1);
    }

    public function test_non_coordinator_non_admin_exports_have_no_personal_columns_even_with_export_permissions(): void
    {
        foreach (['reporter', 'export-auditor'] as $role) {
            Role::findOrCreate($role, 'web');
            $user = User::factory()->create(['role' => $role, 'countrywide_access' => true]);
            $user->givePermissionTo(['exportar registros excel', 'ver detalle de registros']);
            $report = $this->reportWithNationalIds($user);
            $report->beneficiaries()->first()->update(['full_name' => 'PERSONA NO AUTORIZADA', 'birth_date' => '2013-04-05']);
            $this->actingAs($user);
            $sheet = $this->exportWorksheet(['reported' => '', 'include_national_id' => '1', 'is_admin' => '1']);
            $this->assertSame('AC', $sheet->getHighestDataColumn());
            $this->assertSame('A1:AC1', $sheet->getAutoFilter()->getRange());
            $this->assertSame('Período', $sheet->getCell('Y1')->getValue());
            $this->assertSame('Código del Indicador Resumen', $sheet->getCell('L1')->getValue());
            $this->assertSame('Número de listado', $sheet->getCell('Z1')->getValue());
            $listNumbers = \App\Models\Beneficiary::pluck('report_id', 'id');
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $beneficiaryId = $sheet->getCell('A'.$row)->getValue();
                if ($beneficiaryId === null) continue;
                $this->assertSame($listNumbers[$beneficiaryId], $sheet->getCell('Z'.$row)->getValue());
                $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('Z'.$row)->getDataType());
            }
            foreach (['AA' => ['Código de estado', 'TEST'], 'AB' => ['Código de municipio', 'TEST01'], 'AC' => ['Código de parroquia', 'TEST0101']] as $column => [$header, $code]) {
                $this->assertSame($header, $sheet->getCell($column.'1')->getValue());
                $this->assertSame($code, $sheet->getCell($column.'2')->getValue());
            }
            $contents = json_encode($sheet->toArray(), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Cédula', $contents);
            $this->assertStringNotContainsString('Nombre y apellido', $contents);
            $this->assertStringNotContainsString('Fecha de nacimiento', $contents);
            $this->assertStringNotContainsString('PERSONA NO AUTORIZADA', $contents);
            $this->assertStringNotContainsString('000987654', $contents);
            $this->assertStringNotContainsString('=1+1', $contents);
            $this->assertGreaterThan(1, $sheet->getHighestDataRow());
        }
    }

    public function test_geographic_codes_preserve_zeros_and_follow_each_beneficiary_location_and_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = $this->reportWithNationalIds($admin);
        $report->state->update(['code' => '01']);
        $report->municipality->update(['code' => '0101']);
        $report->parish->update(['code' => '010101']);
        $state = State::create(['code' => '02', 'name' => 'Segundo estado']);
        $municipality = Municipality::create(['state_id' => $state->id, 'code' => '0201', 'name' => 'Segundo municipio']);
        $parish = Parish::create(['municipality_id' => $municipality->id, 'code' => '020101', 'name' => 'Segunda parroquia']);
        $otherReport = $report->replicate()->setRelations([]);
        $otherReport->fill(['state_id' => $state->id, 'municipality_id' => $municipality->id, 'parish_id' => $parish->id])->save();
        $otherPerson = $otherReport->beneficiaries()->create(['full_name' => 'Otra persona', 'age' => 30, 'sex' => 'Mujer', 'is_recurrent' => false]);
        $this->actingAs($admin);
        foreach ([null, $report->state_id, $state->id] as $stateFilter) {
            $sheet = $this->exportWorksheet(['reported' => '', 'state_id' => $stateFilter]);
            $this->assertSame($stateFilter === null ? 5 : ($stateFilter === $state->id ? 2 : 4), $sheet->getHighestDataRow());
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $other = (int) $sheet->getCell('A'.$row)->getValue() === $otherPerson->id;
                foreach (['AD' => $other ? '02' : '01', 'AE' => $other ? '0201' : '0101', 'AF' => $other ? '020101' : '010101'] as $column => $code) {
                    $this->assertSame($code, $sheet->getCell($column.$row)->getValue());
                    $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($column.$row)->getDataType());
                    $this->assertSame('@', $sheet->getStyle($column.$row)->getNumberFormat()->getFormatCode());
                }
            }
        }
    }

    public function test_empty_export_still_includes_final_geographic_code_headers(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $sheet = $this->exportWorksheet(['reported' => '']);
        $this->assertSame('Código del Indicador Resumen', $sheet->getCell('L1')->getValue());
        $this->assertSame('Nombre y apellido', $sheet->getCell('AA1')->getValue());
        $this->assertSame('Fecha de nacimiento', $sheet->getCell('AB1')->getValue());
        $this->assertSame('Número de listado', $sheet->getCell('AC1')->getValue());
        $this->assertSame('Código de estado', $sheet->getCell('AD1')->getValue());
        $this->assertSame('Código de municipio', $sheet->getCell('AE1')->getValue());
        $this->assertSame('Código de parroquia', $sheet->getCell('AF1')->getValue());
        $this->assertSame('A1:AF1', $sheet->getAutoFilter()->getRange());
    }

    public function test_coordinator_excel_has_admin_columns_but_only_visible_group_records_and_respects_revocation(): void
    {
        $coordinator = User::factory()->create(['role' => 'coordinator']);
        $own = $this->reportWithNationalIds($coordinator);
        $own->beneficiaries()->first()->update(['full_name' => 'Persona autorizada', 'birth_date' => '2014-02-03']);
        $peer = User::factory()->create(['role' => 'reporter']);
        $shared = $this->reportWithNationalIds($peer);
        $group = \App\Models\UserGroup::create(['name' => 'Equipo de exportación', 'is_active' => true]);
        $group->users()->attach([$coordinator->id, $peer->id]);
        $outsider = User::factory()->create(['role' => 'reporter']);
        $hidden = $this->reportWithNationalIds($outsider);
        $hidden->beneficiaries()->update(['full_name' => 'FUERA DEL EQUIPO']);
        $this->actingAs($coordinator);
        $this->assertFalse($coordinator->isAdministrator());
        $sheet = $this->exportWorksheet(['reported' => '']);
        $this->assertSame('AF', $sheet->getHighestDataColumn());
        $this->assertSame('Cédula', $sheet->getCell('Z1')->getValue());
        $this->assertSame('Nombre y apellido', $sheet->getCell('AA1')->getValue());
        $this->assertSame('Fecha de nacimiento', $sheet->getCell('AB1')->getValue());
        $this->assertSame('000987654', $sheet->getCell('Z2')->getValue());
        $this->assertSame('PERSONA AUTORIZADA', $sheet->getCell('AA2')->getValue());
        $this->assertSame('03/02/2014', $sheet->getCell('AB2')->getFormattedValue());
        $this->assertSame(7, $sheet->getHighestDataRow());
        $this->assertStringNotContainsString('FUERA DEL EQUIPO', json_encode($sheet->toArray()));
        $group->update(['is_active' => false]);
        $this->assertSame(4, $this->exportWorksheet(['reported' => ''])->getHighestDataRow());
        Role::findByName('coordinator', 'web')->revokePermissionTo('exportar registros excel');
        $this->actingAs($coordinator->fresh())->get(route('beneficiaries.export', ['include_national_id' => 1]))->assertForbidden();
        $this->assertFalse($coordinator->fresh()->canExportBeneficiaryPersonalData());
        $this->assertSame(3, $shared->beneficiaries()->count());
    }

    public function test_list_number_identifies_the_original_report_on_every_row_and_preserves_period_filters(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $october = $this->reportWithNationalIds($admin);
        $november = $this->reportWithNationalIds($admin);
        $november->update(['reporting_period' => '2026-11']);
        $expected = \App\Models\Beneficiary::pluck('report_id', 'id')->all();
        $this->actingAs($admin);

        foreach ([['', 6], ['2026-10', 3], ['2026-11', 3], [['2026-10', '2026-11'], 6], ['2026-09', 0]] as [$periods, $count]) {
            $sheet = $this->exportWorksheet(['reported' => '', 'reporting_period' => $periods]);
            $this->assertSame('Número de listado', $sheet->getCell('AC1')->getValue());
            $this->assertEquals(22, $sheet->getColumnDimension('AC')->getWidth());
            $rows = 0;
            for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
                $beneficiaryId = $sheet->getCell('A'.$row)->getValue();
                if ($beneficiaryId === null) continue;
                $this->assertSame($expected[$beneficiaryId], $sheet->getCell('AC'.$row)->getValue());
                $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('AC'.$row)->getDataType());
                $this->assertSame('0', $sheet->getStyle('AC'.$row)->getNumberFormat()->getFormatCode());
                $rows++;
            }
            $this->assertSame($count, $rows);
        }
        $this->assertDatabaseCount('reports', 2);
        $this->assertSame(3, $october->beneficiaries()->count());
        $this->assertSame(3, $november->beneficiaries()->count());
    }

    public function test_admin_export_includes_complete_name_and_real_birth_date_without_guessing_missing_values(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $report = $this->reportWithNationalIds($admin);
        $people = $report->beneficiaries()->get();
        $people[0]->update(['full_name' => 'María José Pérez de González', 'birth_date' => '2014-02-03']);
        $people[1]->update(['full_name' => '=1+1', 'birth_date' => '2000-02-29']);
        $this->actingAs($admin);
        $sheet = $this->exportWorksheet(['reported' => '', 'reporting_period' => ['2026-10']]);
        $this->assertSame('Nombre y apellido', $sheet->getCell('AA1')->getValue());
        $this->assertSame('Fecha de nacimiento', $sheet->getCell('AB1')->getValue());
        $this->assertSame('MARÍA JOSÉ PÉREZ DE GONZÁLEZ', $sheet->getCell('AA2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('AA2')->getDataType());
        $this->assertSame('03/02/2014', $sheet->getCell('AB2')->getFormattedValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('AB2')->getDataType());
        $this->assertSame('dd/mm/yyyy', $sheet->getStyle('AB2')->getNumberFormat()->getFormatCode());
        $this->assertSame("'=1+1", $sheet->getCell('AA3')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('AA3')->getDataType());
        $this->assertSame('29/02/2000', $sheet->getCell('AB3')->getFormattedValue());
        $this->assertSame('', (string) $sheet->getCell('AA4')->getValue());
        $this->assertSame('', (string) $sheet->getCell('AB4')->getValue());
        $this->assertEquals(35, $sheet->getColumnDimension('AA')->getWidth());
        $this->assertEquals(18, $sheet->getColumnDimension('AB')->getWidth());
        $this->assertSame('A1:AF1', $sheet->getAutoFilter()->getRange());
        $this->assertSame('Código de parroquia', $sheet->getCell('AF1')->getValue());
        $this->assertSame(3, $report->beneficiaries()->count());

        $empty = $this->exportWorksheet(['reported' => '', 'reporting_period' => ['2026-09']]);
        $this->assertSame('', (string) $empty->getCell('A2')->getValue());
        $this->assertSame('', (string) $empty->getCell('AB2')->getValue());
        $this->assertSame('Fecha de nacimiento', $empty->getCell('AB1')->getValue());
    }

    private function exportWorksheet(array $filters): Worksheet
    {
        $response = $this->get(route('beneficiaries.export', $filters))->assertOk()->assertDownload();
        $path = tempnam(sys_get_temp_dir(), 'beneficiary-period-export-');
        try {
            file_put_contents($path, $response->streamedContent());

            return IOFactory::load($path)->getActiveSheet();
        } finally {
            @unlink($path);
        }
    }
}
