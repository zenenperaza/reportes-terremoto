<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreReportRequest;
use App\Http\Requests\StoreBeneficiaryEntryRequest;
use App\Http\Requests\ContinueReportBeneficiaryRequest;
use App\Http\Requests\UpdateBeneficiaryRequest;
use App\Http\Requests\UpdateBeneficiaryAttentionRequest;
use App\Http\Requests\UpdateReportRequest;
use App\Models\Beneficiary;
use App\Models\Evidence;
use App\Models\Municipality;
use App\Models\PlaceName;
use App\Models\Report;
use App\Models\Sector;
use App\Models\ServicioActividad;
use App\Models\State;
use App\Models\Proyecto;
use App\Models\User;
use App\Services\ReportDataTable;
use App\Services\ReportContinuation;
use App\Services\ReportDeletionAudit;
use App\Support\ReportPeriod;
use App\Support\SummaryIndicatorFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request): View|JsonResponse|StreamedResponse
    {
        $projectOptions = $this->normalizeProjectFilter($request);
        $this->normalizeStateFilter($request);
        $request->merge(['summary_indicator_ids' => SummaryIndicatorFilter::selection($request)]);
        $request->validate(['user_id' => ['nullable', 'integer', 'min:1'], 'reporting_period' => ReportPeriod::rules(),
            'servicio_actividad_id' => ['nullable', 'integer', 'exists:servicio_actividad,id']]);
        // The service drilldown exposes beneficiaries, not just delivery totals.
        if ($request->filled('servicio_actividad_id')) {
            abort_unless($request->user()->can('ver detalle de registros'), 403);
        }
        $isCoordinator = $request->user()->isCoordinator();
        $reports = collect();

        if ($isCoordinator) {
            if ($request->has('draw')) {
                $request->validate([
                    'draw' => 'required|integer|min:0', 'start' => 'nullable|integer|min:0',
                    'length' => 'nullable|integer', 'search.value' => 'nullable|string|max:200',
                    'order' => 'nullable|array|max:16', 'order.*.column' => 'required|integer|min:0',
                    'order.*.dir' => 'required|in:asc,desc',
                    'from' => 'nullable|date_format:Y-m-d',
                    'to' => 'nullable|date_format:Y-m-d', 'reported' => 'nullable|in:0,1',
                    'export_type' => 'nullable|in:copy,csv,excel,pdf,print',
                ]);

                if ($request->filled('export_type')) {
                    $permission = match ($request->input('export_type')) {
                        'excel' => 'exportar registros excel',
                        'pdf' => 'exportar registros pdf',
                        default => 'solo ver registros',
                    };
                    abort_unless($request->user()->can($permission), 403);
                }

                return app(ReportDataTable::class)->response($request, $this->filteredBeneficiaries($request));
            }
        } else {
            $reports = $this->filteredReports($request)
                ->with(['user', 'state', 'municipality', 'parish', 'sector', 'activity', 'proyecto', 'indicadorProyecto.indicador', 'actividadIndicador.actividad', 'serviciosActividad.servicio'])
                ->withCount('beneficiaries')
                ->withCount(['beneficiaries as unreported_beneficiaries_count' => fn (Builder $query) => $query->whereNull('reported_at')])
                ->latest('created_at')
                ->latest('id')
                ->get();
        }

        return view('reports.index', [
            'reports' => $reports,
            'selectedService' => $request->filled('servicio_actividad_id')
                ? ServicioActividad::with(['servicio', 'actividadIndicador.actividad', 'actividadIndicador.indicadorProyecto.indicador'])
                    ->when(! $request->user()->isAdministrator(), fn (Builder $query) => $query->whereHas('reports',
                        fn (Builder $reports) => $request->user()->constrainVisibleReports($reports)))
                    ->find($request->integer('servicio_actividad_id')) : null,
            'states' => State::orderBy('name')->get(['id', 'name']),
            'isCoordinator' => $isCoordinator,
            'serverColumns' => $isCoordinator ? ReportDataTable::columns($request->user()) : [],
            'canViewPersonalData' => $request->user()->isAdministrator(),
            'registeringUsers' => User::withTrashed()->whereIn('id', $request->user()->constrainVisibleReports(Report::query())->select('reports.user_id'))
                ->orderBy('name')->orderBy('id')->get(['id', 'name']),
            'projectOptions' => $projectOptions,
            'filters' => $request->only(['project_ids', 'state_id', 'reported', 'from', 'to', 'user_id', 'reporting_period', 'servicio_actividad_id', 'summary_indicator_ids']),
            'summaryIndicatorOptions' => SummaryIndicatorFilter::options($request->user()),
            'periodOptions' => ReportPeriod::options($request->user()->constrainVisibleReports(Report::query())),
        ]);
    }

    public function lists(Request $request): View
    {
        $projectOptions = $this->normalizeProjectFilter($request);
        $this->normalizeStateFilter($request);
        $request->merge(['summary_indicator_ids' => SummaryIndicatorFilter::selection($request)]);
        $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'], 'reporting_period' => ReportPeriod::rules(),
            'servicio_actividad_id' => ['nullable', 'integer', 'exists:servicio_actividad,id'],
            'reported' => ['nullable', Rule::in(['0', '1'])],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:200'],
        ], ['to.after_or_equal' => 'La fecha hasta no puede ser anterior a la fecha desde.']);
        if ($request->filled('servicio_actividad_id')) abort_unless($request->user()->can('ver detalle de registros'), 403);

        $query = $this->filteredReports($request);
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $query->where(function (Builder $match) use ($search): void {
                $match->where('place_name', 'like', '%'.$search.'%')
                    ->orWhereHas('proyecto', fn (Builder $project) => $project->where('codigo', 'like', '%'.$search.'%')
                        ->orWhere('nombre_alias', 'like', '%'.$search.'%')->orWhere('descripcion', 'like', '%'.$search.'%'))
                    ->orWhereHas('indicadorProyecto.indicador', fn (Builder $indicator) => $indicator->where('codigo', 'like', '%'.$search.'%')
                        ->orWhere('descripcion', 'like', '%'.$search.'%'))
                    ->orWhereHas('activity', fn (Builder $activity) => $activity->where('code', 'like', '%'.$search.'%')->orWhere('title', 'like', '%'.$search.'%'))
                    ->orWhereHas('user', fn (Builder $user) => $user->where('name', 'like', '%'.$search.'%'));
                if (preg_match('/^#?\d+$/', $search)) $match->orWhere('reports.id', (int) ltrim($search, '#'));
            });
        }
        // Each saved Report already is a list. Never regroup or merge historical loads.
        $reports = $query->with(['proyecto', 'indicadorProyecto.indicador', 'activity', 'user'])
            ->withCount('beneficiaries')->withCount(['beneficiaries as unreported_beneficiaries_count' => fn (Builder $people) => $people->whereNull('reported_at')])
            ->latest('created_at')->latest('id')->paginate(20)->withQueryString()
            ->appends(['reporting_period' => ReportPeriod::selection($request->input('reporting_period'))]);
        $visible = $request->user()->constrainVisibleReports(Report::query());

        return view('reports.lists', [
            'reports' => $reports, 'projectOptions' => $projectOptions,
            'states' => State::orderBy('name')->get(['id', 'name']),
            'periodOptions' => ReportPeriod::options($visible),
            'registeringUsers' => User::withTrashed()->whereIn('id', (clone $visible)->select('reports.user_id'))->orderBy('name')->get(['id', 'name']),
            'summaryIndicatorOptions' => SummaryIndicatorFilter::options($request->user()),
            'filters' => $request->only(['project_ids', 'state_id', 'reported', 'from', 'to', 'user_id', 'reporting_period', 'servicio_actividad_id', 'summary_indicator_ids', 'q']),
        ]);
    }

    public function create(Request $request): View
    {
        ReportPeriod::assertOpen(ReportPeriod::current());
        $projects = $this->availableProjects($request);
        $selectedProjectId = old('proyecto_id', $projects->count() === 1 ? $projects->first()->id : null);
        $locations = $this->availableLocations($request, $projects);

        return view('reports.create', [
            'reportingPeriod' => ReportPeriod::current(),
            'projects' => $projects,
            'projectIndicatorOptions' => $this->projectIndicatorOptions($projects),
            'selectedProjectId' => $selectedProjectId,
            'organizations' => config('reports.organizations'),
            'states' => $locations['states'],
            'projectLocationOptions' => $this->projectLocationOptions($projects),
            'communityLocation' => false,
            'communityMunicipalities' => collect(),
            'communityParishes' => collect(),
            'placeNames' => $locations['placeNames'],
            'beneficiaryOptions' => config('reports.beneficiary_options'),
            'user' => $request->user(),
        ]);
    }

    public function edit(Request $request, Report $report): View
    {
        $this->ensureEditable($request, $report, $request->has('beneficiary') ? 'editar beneficiarios' : 'editar registros');
        return $this->existingReportForm($request, $report);
    }

    public function resume(Request $request, Report $report): View
    {
        app(ReportContinuation::class)->assertAllowed($request->user(), $report);
        return $this->existingReportForm($request, $report, true);
    }

    private function existingReportForm(Request $request, Report $report, bool $continuing = false): View
    {
        $report->load(['beneficiaries', 'evidences', 'serviciosActividad', 'indicadorProyecto', 'state', 'municipality', 'parish']);
        $requestedBeneficiaryId = $request->integer('beneficiary');
        $editingBeneficiary = ! $continuing && $request->has('beneficiary')
            ? $report->beneficiaries->firstWhere('id', $requestedBeneficiaryId)
            : null;
        abort_if(! $continuing && $request->has('beneficiary') && ! $editingBeneficiary, 404);
        $editBeneficiaryId = $editingBeneficiary?->id;

        $projects = $this->availableProjects($request, $report->proyecto_id);
        $locations = $this->availableLocations($request, $projects);
        $selectedProjectId = old('proyecto_id', $report->proyecto_id);
        // Always start from the stored snapshot, even if the catalog has changed.
        $communityLocation = false;

        return view('reports.create', [
            'report' => $report,
            'continuing' => $continuing,
            'storedAssociatedIds' => DB::table('report_indicator_copies')->where('source_report_id', $report->id)->pluck('indicator_assignment_id')->all(),
            'reportingPeriod' => $report->reporting_period,
            'projects' => $projects,
            'projectIndicatorOptions' => $this->projectIndicatorOptions($projects),
            'selectedProjectId' => $continuing ? $report->proyecto_id : $selectedProjectId,
            'organizations' => config('reports.organizations'),
            'states' => $locations['states'],
            'projectLocationOptions' => $this->projectLocationOptions($projects),
            'communityLocation' => $communityLocation,
            'communityMunicipalities' => $communityLocation
                ? State::find($report->state_id)?->municipalities()->orderBy('name')->get(['id', 'name']) ?? collect()
                : collect(),
            'communityParishes' => $communityLocation
                ? Municipality::find($report->municipality_id)?->parishes()->orderBy('name')->get(['id', 'name', 'latitude', 'longitude']) ?? collect()
                : collect(),
            'placeNames' => $locations['placeNames'],
            'beneficiaryOptions' => config('reports.beneficiary_options'),
            'user' => $request->user(),
            'editBeneficiaryId' => $editBeneficiaryId,
            'editingBeneficiary' => $editingBeneficiary,
            'initialSummary' => $this->beneficiarySummary($editingBeneficiary ? [$editingBeneficiary->toArray()] : $report->beneficiaries->toArray()),
        ]);
    }

    public function update(UpdateReportRequest $request, Report $report): RedirectResponse|JsonResponse
    {
        $this->ensureEditable($request, $report);
        $data = $request->validated();
        $serviceIds = $data['servicio_actividad_ids'] ?? [];
        unset($data['servicio_actividad_ids'], $data['sector_proyecto_id']);
        unset($data['evidence_1'], $data['evidence_2'], $data['evidence_3']);

        if (! empty($data['proyecto_id']) && (int) $data['indicador_proyecto_id'] !== (int) $report->indicador_proyecto_id) {
            $data['sector_id'] = \App\Models\IndicadorProyecto::findOrFail($data['indicador_proyecto_id'])->asignacionSector->sector_id;
            $data['activity_id'] = null;
        }

        DB::transaction(function () use ($request, $report, $data, $serviceIds): void {
            $report = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();
            $this->ensureEditable($request, $report);
            $dateChanged = $report->report_date->format('Y-m-d') !== \Carbon\CarbonImmutable::parse($data['report_date'])->format('Y-m-d');
            $report->update($data);
            if ($dateChanged) {
                foreach ($report->beneficiaries()->whereNotNull('birth_date')->get() as $person) {
                    $age = (int) $person->birth_date->diffInYears($report->report_date);
                    $changes = ['age' => $age];
                    if ($age >= 18) {
                        $changes += ['caregiver_national_id' => null, 'caregiver_full_name' => null, 'caregiver_relationship' => null];
                    }
                    $person->update($changes);
                }
            }
            $report->serviciosActividad()->sync($serviceIds);
            $this->storeEvidence($report, $request);
            $this->syncBeneficiarySummary($report);
        });

        \App\Support\SystemNotifications::reportChange($request->user(), $report, 'updated');
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Registro actualizado correctamente.',
                'url' => route('reports.show', $report),
            ]);
        }

        return redirect()->route('reports.show', $report)->with('success', 'Registro actualizado correctamente.');
    }

    public function store(StoreReportRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $associatedIds = $data['associated_indicator_ids'] ?? [];
        unset($data['associated_indicator_ids']);
        $data['reporting_period'] = ReportPeriod::forNewReport($request);
        $beneficiaries = array_map(fn (array $person): array => $person + ['nationality' => Beneficiary::DEFAULT_NATIONALITY, 'is_recurrent' => false], $data['beneficiaries']);
        $serviceIds = $data['servicio_actividad_ids'] ?? [];
        unset($data['beneficiaries'], $data['servicio_actividad_ids'], $data['sector_proyecto_id'], $data['evidence_1'], $data['evidence_2'], $data['evidence_3']);

        $summary = $this->beneficiarySummary($beneficiaries);
        $data['user_id'] = $request->user()->id;
        $data['total_beneficiaries'] = $summary['total'];
        $data['recurrence_status'] = $summary['recurrence_status'];
        $data['beneficiary_breakdown'] = $summary['breakdown'];
        $data['people_with_disabilities'] = $summary['people_with_disabilities'];
        $data['indigenous_people'] = $summary['indigenous_people'];
        $data['pregnant_or_lactating_women'] = $summary['pregnant_or_lactating_women'];

        $report = DB::transaction(function () use ($data, $beneficiaries, $request, $serviceIds, $associatedIds): Report {
            // Serialize new attendances in this project, including simultaneous registrations.
            Proyecto::whereKey($data['proyecto_id'])->lockForUpdate()->firstOrFail();
            $report = Report::create($data);
            $report->serviciosActividad()->sync($serviceIds);
            foreach ($beneficiaries as &$person) {
                $person = app(\App\Services\BeneficiaryRecurrence::class)->forRegistration((int) $report->proyecto_id, $person);
                $report->beneficiaries()->create($person);
            }
            unset($person);
            $this->syncBeneficiarySummary($report);

            foreach ([1, 2, 3] as $slot) {
                $file = $request->file("evidence_{$slot}");
                if (! $file) {
                    continue;
                }

                $filename = Str::uuid().'.'.$file->getClientOriginalExtension();
                $path = Storage::disk('local')->putFileAs("reports/{$report->id}", $file, $filename);
                $report->evidences()->create([
                    'slot' => $slot,
                    'original_name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size' => $file->getSize(),
                ]);
            }

            $this->saveAssociatedCopies($request, $report, $associatedIds, $beneficiaries, true);

            return $report;
        });

        \App\Support\SystemNotifications::reportChange($request->user(), $report, 'created');
        return redirect()->route('reports.show', $report)->with('success', 'Registro enviado correctamente para su seguimiento.');
    }

    public function storeBeneficiary(StoreBeneficiaryEntryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $associatedIds = $data['associated_indicator_ids'] ?? [];
        unset($data['associated_indicator_ids']);
        $beneficiaryData = $data['beneficiary'] + ['nationality' => Beneficiary::DEFAULT_NATIONALITY, 'is_recurrent' => false];
        $reportId = $data['report_id'] ?? null;
        $serviceIds = $data['servicio_actividad_ids'] ?? [];
        unset($data['beneficiary'], $data['report_id'], $data['servicio_actividad_ids'], $data['sector_proyecto_id'], $data['evidence_1'], $data['evidence_2'], $data['evidence_3']);

        [$report, $beneficiary, $summary, $createdReport, $copies] = DB::transaction(function () use ($request, $data, $beneficiaryData, $reportId, $serviceIds, $associatedIds): array {
            Proyecto::whereKey($data['proyecto_id'])->lockForUpdate()->firstOrFail();
            if ($reportId) {
                $report = Report::lockForUpdate()->findOrFail($reportId);
                if ($request->routeIs('reports.continue-beneficiary')) {
                    app(ReportContinuation::class)->assertAllowed($request->user(), $report, true);
                } else {
                    $this->ensureEditable($request, $report);
                }
                abort_unless($this->headersMatch($report, $data, $serviceIds), 409, 'Los encabezados cambiaron. Guarde el beneficiario como un nuevo registro.');

                if (! $request->routeIs('reports.continue-beneficiary')) {
                    $report->update([
                        'latitude' => $data['latitude'] ?? null,
                        'longitude' => $data['longitude'] ?? null,
                        'altitude' => $data['altitude'] ?? null,
                        'gps_accuracy' => $data['gps_accuracy'] ?? null,
                        'activity_details' => $data['activity_details'] ?? null,
                        'qualitative_notes' => $data['qualitative_notes'] ?? null,
                    ]);
                }
                $createdReport = false;
            } else {
                $summary = $this->beneficiarySummary([$beneficiaryData]);
                $report = Report::create(array_merge($data, [
                    'reporting_period' => ReportPeriod::forNewReport($request),
                    'user_id' => $request->user()->id,
                    'total_beneficiaries' => $summary['total'],
                    'recurrence_status' => $summary['recurrence_status'],
                    'beneficiary_breakdown' => $summary['breakdown'],
                    'people_with_disabilities' => $summary['people_with_disabilities'],
                    'indigenous_people' => $summary['indigenous_people'],
                    'pregnant_or_lactating_women' => $summary['pregnant_or_lactating_women'],
                ]));
                $report->serviciosActividad()->sync($serviceIds);
                $createdReport = true;
            }

            $beneficiaryData = app(\App\Services\BeneficiaryRecurrence::class)->forRegistration((int) $report->proyecto_id, $beneficiaryData);
            $beneficiary = $report->beneficiaries()->create($beneficiaryData);
            $this->storeEvidence($report, $request);
            $summary = $this->syncBeneficiarySummary($report);
            $copies = $this->saveAssociatedCopies($request, $report, $associatedIds, [$beneficiaryData], $createdReport);

            return [$report->fresh(), $beneficiary->fresh(), $summary, $createdReport, $copies];
        });

        \App\Support\SystemNotifications::reportChange($request->user(), $report, $createdReport ? 'created' : 'updated');
        return response()->json([
            'message' => $copies ? 'Beneficiario guardado en el indicador principal y en '.count($copies).' indicador(es) asociado(s).' : ($createdReport ? 'Registro creado y beneficiario guardado correctamente.' : 'Beneficiario guardado correctamente.'),
            'associated_reports' => $copies,
            'report' => [
                'id' => $report->id,
                'url' => route('reports.show', $report),
                'resume_url' => app(ReportContinuation::class)->allows($request->user(), $report) ? route('reports.resume', $report) : null,
                'total_beneficiaries' => $report->total_beneficiaries,
            ],
            'beneficiary' => $beneficiary,
            'summary' => $summary,
        ], $createdReport ? 201 : 200);
    }

    public function continueBeneficiary(ContinueReportBeneficiaryRequest $request, Report $report): JsonResponse
    {
        return $this->storeBeneficiary($request);
    }

    public function updateBeneficiary(UpdateBeneficiaryRequest $request, Beneficiary $beneficiary): JsonResponse
    {
        $report = $beneficiary->report;
        $this->ensureEditable($request, $report, 'editar beneficiarios');
        $beneficiary->update($request->validated());
        $summary = $this->syncBeneficiarySummary($report);
        \App\Support\SystemNotifications::reportChange($request->user(), $report, 'updated');

        return response()->json([
            'message' => 'Beneficiario actualizado correctamente.',
            'beneficiary' => $beneficiary->fresh(),
            'summary' => $summary,
        ]);
    }

    public function updateBeneficiaryAttention(UpdateBeneficiaryAttentionRequest $request, Beneficiary $beneficiary): JsonResponse
    {
        $originalReportId = $beneficiary->report_id;
        $this->ensureEditable($request, $beneficiary->report, 'editar beneficiarios');
        abort_if($request->filled('source_report_id') && $request->integer('source_report_id') !== $originalReportId,
            409, 'El beneficiario cambió de registro. Recargue la página antes de editar.');
        $data = $request->validated();
        $beneficiaryData = $data['beneficiary'];
        $serviceIds = $data['servicio_actividad_ids'] ?? [];
        unset($data['beneficiary'], $data['report_id'], $data['source_report_id'], $data['servicio_actividad_ids'], $data['sector_proyecto_id'], $data['is_community_location']);
        unset($data['evidence_1'], $data['evidence_2'], $data['evidence_3']);

        // Clear old hierarchy links when switching between project and legacy catalogs.
        if (! empty($data['proyecto_id']) && (int) $data['indicador_proyecto_id'] !== (int) $beneficiary->report->indicador_proyecto_id) {
            $data['sector_id'] = \App\Models\IndicadorProyecto::findOrFail($data['indicador_proyecto_id'])->asignacionSector->sector_id;
            $data['activity_id'] = null;
        } elseif (! empty($data['proyecto_id'])) {
            unset($data['sector_id'], $data['activity_id']);
        } else {
            $data['proyecto_id'] = $data['indicador_proyecto_id'] = null;
        }
        $data['actividad_indicador_id'] = $data['actividad_indicador_id'] ?? null;
        $createdDirectory = null;

        try {
            [$target, $beneficiary, $summary, $separated] = DB::transaction(function () use ($request, $beneficiary, $originalReportId, $data, $beneficiaryData, $serviceIds, &$createdDirectory): array {
                $source = Report::whereKey($originalReportId)->lockForUpdate()->firstOrFail();
                $this->ensureEditable($request, $source, 'editar beneficiarios');
                $beneficiary = Beneficiary::whereKey($beneficiary->id)->lockForUpdate()->firstOrFail();
                abort_unless($beneficiary->report_id === $source->id, 409, 'El beneficiario cambió de registro. Recargue la página antes de editar.');

                $candidate = clone $source;
                $candidate->fill($data);
                $currentServices = $source->serviciosActividad()->pluck('servicio_actividad.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $newServices = collect($serviceIds)->map(fn ($id) => (int) $id)->sort()->values()->all();
                $changed = $candidate->isDirty() || $currentServices !== $newServices
                    || $request->hasFile('evidence_1') || $request->hasFile('evidence_2') || $request->hasFile('evidence_3');
                $separated = $changed && $source->beneficiaries()->count() > 1;
                $target = $source;

                if ($separated) {
                    $target = $source->replicate()->setRelations([]);
                    // A correction is not a new attendance: keep its original registration date and author.
                    $target->created_at = $source->created_at;
                    $target->fill($data)->save();
                    $createdDirectory = 'reports/'.$target->id;
                    foreach ($source->evidences()->get() as $evidence) {
                        $path = $createdDirectory.'/'.Str::uuid().'.'.pathinfo($evidence->path, PATHINFO_EXTENSION);
                        if (! Storage::disk('local')->copy($evidence->path, $path)) {
                            throw new \RuntimeException('No se pudo conservar una evidencia. No se guardaron los cambios.');
                        }
                        $target->evidences()->create(array_merge($evidence->only(['slot', 'original_name', 'mime_type', 'size']), ['path' => $path]));
                    }
                } elseif ($changed) {
                    $target->update($data);
                }

                if ($changed) {
                    $target->serviciosActividad()->sync($serviceIds);
                    $this->storeEvidence($target, $request);
                }
                $beneficiary->fill($beneficiaryData);
                $beneficiary->report_id = $target->id;
                $beneficiary->save();
                $summary = $this->syncBeneficiarySummary($target);
                if ($separated) {
                    $this->syncBeneficiarySummary($source);
                }

                return [$target, $beneficiary, $summary, $separated];
            });
        } catch (\Throwable $exception) {
            if ($createdDirectory !== null) {
                Storage::disk('local')->deleteDirectory($createdDirectory);
            }
            throw $exception;
        }

        \App\Support\SystemNotifications::reportChange($request->user(), $target, 'updated');
        return response()->json([
            'message' => $separated
                ? 'Beneficiario actualizado y separado del grupo original. Los demás beneficiarios no cambiaron.'
                : 'Beneficiario actualizado correctamente.',
            'beneficiary' => $beneficiary->fresh(),
            'report' => ['id' => $target->id, 'url' => route('reports.show', $target)],
            'summary' => $summary,
            'separated' => $separated,
        ]);
    }

    public function destroyBeneficiary(Request $request, Beneficiary $beneficiary): JsonResponse
    {
        return DB::transaction(function () use ($request, $beneficiary): JsonResponse {
            $report = Report::whereKey($beneficiary->report_id)->lockForUpdate()->firstOrFail();
            $this->ensureEditable($request, $report, 'eliminar beneficiarios');
            $person = Beneficiary::whereKey($beneficiary->id)->where('report_id', $report->id)->lockForUpdate()->firstOrFail();
            $lastPerson = $report->beneficiaries()->count() === 1;
            abort_if($lastPerson && ! $request->user()->can('eliminar registros'),
                403, 'Para eliminar el último beneficiario también necesita el permiso de eliminar registros.');
            abort_if($lastPerson && ! $request->user()->isAdministrator(),
                403, 'Solo un administrador puede eliminar el último beneficiario, ya que esta acción elimina el registro completo.');

            $audit = app(ReportDeletionAudit::class);
            $reason = $audit->reason($request);
            $person->delete();
            if ($lastPerson) $report->delete();
            $summary = $lastPerson ? $this->emptyBeneficiarySummary() : $this->syncBeneficiarySummary($report);
            $audit->record($request, $report, collect([$person]), $reason, $lastPerson);

            if ($lastPerson) Storage::disk('local')->deleteDirectory("reports/{$report->id}");
            \App\Support\SystemNotifications::reportChange($request->user(), $report, 'deleted');

            return response()->json([
                'message' => $lastPerson
                    ? 'Beneficiario eliminado. Como era el único, también se eliminó el registro.'
                    : 'Beneficiario eliminado correctamente.',
                'report_deleted' => $lastPerson,
                'summary' => $summary,
            ]);
        });
    }

    public function show(Request $request, Report $report): View
    {
        $this->ensureVisible($request, $report);
        $report->load(['user', 'state', 'municipality', 'parish', 'sector', 'activity', 'proyecto', 'indicadorProyecto.indicador', 'actividadIndicador.actividad', 'serviciosActividad.servicio', 'beneficiaries', 'evidences', 'reviewer']);
        $periodClosed = ReportPeriod::isClosed($report->reporting_period);

        return view('reports.show', [
            'report' => $report,
            'periodClosed' => $periodClosed,
            'canContinueReport' => app(ReportContinuation::class)->allows($request->user(), $report),
            'isCoordinator' => $request->user()->isCoordinator(),
            'canEditReport' => !$periodClosed && $request->user()->can('editar registros')
                && $request->user()->canManageGroupReport($report)
                && $report->status !== 'reviewed',
            'canEditBeneficiaries' => !$periodClosed && $request->user()->can('editar beneficiarios')
                && $request->user()->canManageGroupReport($report)
                && $report->status !== 'reviewed',
            'canDeleteBeneficiaries' => !$periodClosed && $request->user()->can('eliminar beneficiarios')
                && $request->user()->canManageGroupReport($report)
                && $report->status !== 'reviewed'
                && ($report->beneficiaries->count() > 1
                    || ($request->user()->isAdministrator() && $request->user()->can('eliminar registros'))),
            'canDeleteReport' => !$periodClosed && $request->user()->can('eliminar registros'),
            'beneficiaryOptions' => config('reports.beneficiary_options'),
            'beneficiaryEditData' => $report->beneficiaries->keyBy('id')->map(fn (Beneficiary $beneficiary): array => [
                'id' => $beneficiary->id,
                'has_informed_consent' => $beneficiary->has_informed_consent,
                'full_name' => $beneficiary->full_name,
                'birth_date' => $beneficiary->birth_date?->format('Y-m-d'),
                'age' => $beneficiary->age,
                'sex' => $beneficiary->sex,
                'national_id' => $beneficiary->national_id,
                'nationality' => $beneficiary->nationality,
                'caregiver_national_id' => $beneficiary->caregiver_national_id,
                'caregiver_full_name' => $beneficiary->caregiver_full_name,
                'caregiver_relationship' => $beneficiary->caregiver_relationship,
                'phone' => $beneficiary->phone,
                'disability' => $beneficiary->disability ?: 'Ninguna',
                'ethnicity' => $beneficiary->ethnicity ?: 'Ninguna',
                'pregnant_lactating' => $beneficiary->pregnant_lactating ?: 'Ninguna',
                'is_recurrent' => $beneficiary->is_recurrent,
            ]),
        ]);
    }

    public function destroy(Request $request, Report $report): RedirectResponse
    {
        abort_unless($request->user()->can('eliminar registros'), 403);
        ReportPeriod::assertOpen($report->reporting_period, true);

        $reportId = $report->id;

        DB::transaction(function () use ($request, $report): void {
            $report = Report::whereKey($report->id)->lockForUpdate()->firstOrFail();
            ReportPeriod::assertOpen($report->reporting_period, true);
            $audit = app(ReportDeletionAudit::class);
            $reason = $audit->reason($request);
            $people = $report->beneficiaries()->lockForUpdate()->get(['id', 'full_name', 'national_id']);
            $report->delete();
            $audit->record($request, $report, $people, $reason, true);
        });

        Storage::disk('local')->deleteDirectory("reports/{$reportId}");

        \App\Support\SystemNotifications::reportChange($request->user(), $report, 'deleted');
        return redirect()->route('reports.index')->with('success', 'El registro y sus beneficiarios fueron eliminados correctamente.');
    }

    public function review(Request $request, Report $report): RedirectResponse
    {
        abort_unless($request->user()->isCoordinator(), 403);
        $this->ensureVisible($request, $report);
        ReportPeriod::assertOpen($report->reporting_period, true);
        $report->update([
            'status' => 'reviewed',
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
        ]);

        return back()->with('success', 'El registro fue marcado como revisado.');
    }

    public function downloadEvidence(Request $request, Evidence $evidence): StreamedResponse
    {
        $this->ensureVisible($request, $evidence->report);
        abort_unless(Storage::disk('local')->exists($evidence->path), 404);

        return Storage::disk('local')->download($evidence->path, $evidence->original_name);
    }

    public function export(Request $request): StreamedResponse
    {
        abort_unless($request->user()->isAdministrator(), 403);
        $this->normalizeProjectFilter($request);
        $this->normalizeStateFilter($request);
        $request->validate(['user_id' => ['nullable', 'integer', 'min:1'], 'reporting_period' => ReportPeriod::rules(),
            'servicio_actividad_id' => ['nullable', 'integer', 'exists:servicio_actividad,id']]);
        if ($request->filled('servicio_actividad_id')) {
            abort_unless($request->user()->can('solo ver registros') && $request->user()->can('ver detalle de registros'), 403);
        }
        $beneficiaries = $this->filteredBeneficiaries($request)
            ->with(['report.state', 'report.municipality', 'report.parish', 'report.sector', 'report.activity', 'report.proyecto', 'report.indicadorProyecto.indicador', 'report.indicadorProyecto.asignacionSector.sector', 'report.actividadIndicador.actividad', 'report.serviciosActividad.servicio'])
            ->latest('created_at')
            ->latest('id')
            ->get();

        return response()->streamDownload(function () use ($beneficiaries): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'ID registro', 'Fecha', 'Organización', 'Estado', 'Municipio', 'Parroquia', 'Sector', 'Indicadores',
                'Nombres', 'Cédula', 'Teléfono',
                'Edad', 'Sexo', 'Discapacidad', 'Indígena',
                'Embarazada o lactante', 'Recurrente', 'Reportado', 'Fecha de reporte', 'Estado de revisión',
                'Código del proyecto', 'Código del indicador', 'Actividad', 'Servicios', 'N.º de servicios del registro',
            ]);

            foreach ($beneficiaries as $beneficiary) {
                $report = $beneficiary->report;

                fputcsv($out, [
                    $report->id, $report->report_date->format('Y-m-d'), $report->organization,
                    $report->state->name, $report->municipality->name, $report->parish->name,
                    $report->sector?->name ?? $report->indicadorProyecto?->asignacionSector?->sector?->name,
                    $report->indicadorProyecto?->indicador?->descripcion ?? $report->activity?->title,
                    $beneficiary->full_name, $beneficiary->national_id, $beneficiary->phone,
                    $beneficiary->age, $beneficiary->sex,
                    $beneficiary->disability, $beneficiary->ethnicity, $beneficiary->pregnant_lactating,
                    $beneficiary->is_recurrent ? 'Sí' : 'No',
                    $beneficiary->reported_at ? 'Sí' : 'No',
                    $beneficiary->reported_at?->format('Y-m-d'), $report->status,
                    $report->proyecto?->codigo,
                    $report->indicadorProyecto?->indicador?->codigo ?? $report->activity?->code,
                    $report->actividadIndicador?->actividad?->descripcion,
                    $report->serviciosActividad->pluck('servicio.nombre')->filter()->join(' | '),
                    $report->serviciosActividad->count(),
                ]);
            }
            fclose($out);
        }, 'registro-respuesta-asonacop-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function availableProjects(Request $request, ?int $includeProjectId = null)
    {
        return Proyecto::query()
            ->with(['donante', 'estados:id', 'municipios:id', 'lugares:id', 'asignacionesIndicadores' => fn ($query) => $query
                ->with([
                    'indicador.indicatorGroup',
                    'indicadoresAsociados' => fn ($associated) => $associated->where('indicador_proyecto.estatus', true)->whereNotNull('sector_proyecto_id'),
                    'asignacionSector.sector',
                    'asignacionesActividades' => fn ($activities) => $activities
                        ->with(['actividad', 'asignacionesServicios' => fn ($services) => $services->with('servicio')->where('estatus', true)])
                        ->where('estatus', true),
                ])->whereNotNull('sector_proyecto_id')->where('estatus', true)])
            ->where(function ($query) use ($includeProjectId): void {
                $query->where('estatus', true);
                if ($includeProjectId) $query->orWhere('proyectos.id', $includeProjectId);
            })
            ->when(! $request->user()->isAdministrator(), fn ($query) => $query->whereHas('users', fn ($users) => $users->whereKey($request->user()->id)))
            ->orderBy('codigo')->get();
    }

    private function availableLocations(Request $request, $projects): array
    {
        $user = $request->user();
        $basePlaces = PlaceName::query()
            ->with(['state:id,name', 'municipality:id,name', 'parish:id,name'])
            ->whereNotNull('state_id')->whereNotNull('municipality_id')
            ->whereNotNull('parish_id')->whereNotNull('installation_type')->orderBy('name');

        if ($projects->isEmpty()) {
            return [
                'states' => State::orderBy('name')->get(['id', 'name']),
                'placeNames' => collect(),
            ];
        }

        $projectStateIds = $projects->flatMap->estados->pluck('id')->unique();
        $municipalitiesByState = Municipality::whereIn('state_id', $projectStateIds)
            ->get(['id', 'state_id'])->groupBy('state_id');
        $projectMunicipalityIds = $projects->flatMap(fn (Proyecto $project) => $project->municipios->isEmpty()
            ? $project->estados->flatMap(fn ($state) => $municipalitiesByState->get($state->id, collect()))->pluck('id')
            : $project->municipios->pluck('id')
        )->unique();
        $municipalityStates = $municipalitiesByState->flatten()->keyBy('id');

        if (! $user->isAdministrator() && ! $user->countrywide_access) {
            $user->loadMissing(['assignedStates:id', 'assignedMunicipalities:id,state_id']);
            $fullStateIds = $user->assignedStates->pluck('id');
            $specificMunicipalityIds = $user->assignedMunicipalities->pluck('id');
            $projectStateIds = $projectStateIds->filter(fn ($id) => $fullStateIds->contains($id)
                || $user->assignedMunicipalities->contains('state_id', $id));
            $projectMunicipalityIds = $projectMunicipalityIds->filter(fn ($id) => $specificMunicipalityIds->contains($id)
                || $fullStateIds->contains($municipalityStates->get($id)?->state_id));
        }

        $placeNames = $basePlaces
            ->whereHas('proyectos', fn ($query) => $query->whereIn('proyectos.id', $projects->modelKeys()))
            ->whereIn('state_id', $projectStateIds)
            ->whereIn('municipality_id', $projectMunicipalityIds)
            ->get([
                'id', 'name', 'state_id', 'municipality_id', 'parish_id', 'installation_type',
                'latitude', 'longitude', 'altitude', 'gps_accuracy',
            ]);

        return [
            'states' => State::whereIn('id', $projectStateIds)->orderBy('name')->get(['id', 'name']),
            'placeNames' => $placeNames,
        ];
    }

    private function projectLocationOptions($projects): array
    {
        return $projects->mapWithKeys(fn (Proyecto $project) => [$project->id => [
            'states' => $project->estados->pluck('id')->values()->all(),
            'municipalities' => $project->municipios->pluck('id')->values()->all(),
            'allStateMunicipalities' => $project->municipios->isEmpty(),
            'places' => $project->lugares->modelKeys(),
        ]])->all();
    }

    private function projectIndicatorOptions($projects): array
    {
        return $projects->mapWithKeys(function (Proyecto $project): array {
            return [$project->id => $project->asignacionesIndicadores->map(function ($assignment): array {
                return [
                    'id' => $assignment->id,
                    'sectorProjectId' => $assignment->sector_proyecto_id,
                    'sectorId' => $assignment->asignacionSector?->sector_id,
                    'sectorCode' => $assignment->asignacionSector?->sector?->codigo,
                    'sectorTitle' => $assignment->asignacionSector?->sector?->descripcion
                        ?: $assignment->asignacionSector?->sector?->name,
                    'code' => $assignment->indicador->codigo,
                    'title' => $assignment->indicador->descripcion,
                    'shortName' => $assignment->indicador->nombre_corto,
                    'unit' => $assignment->indicador->unidad_conteo,
                    'coordination' => $assignment->indicador->espacio_coordinacion,
                    'groupId' => $assignment->indicador->indicator_group_id,
                    'groupName' => $assignment->indicador->indicatorGroup?->name,
                    'groupDescription' => $assignment->indicador->indicatorGroup?->description,
                    'groupOrder' => $assignment->indicador->indicatorGroup?->sort_order,
                    'ageFrom' => $assignment->indicador->edad_desde,
                    'ageTo' => $assignment->indicador->edad_hasta,
                    'associatedIds' => $assignment->indicadoresAsociados->pluck('id')->values()->all(),
                    'activities' => $assignment->asignacionesActividades->map(function ($projectActivity): array {
                        return [
                            'id' => $projectActivity->id,
                            'title' => $projectActivity->actividad->codigo.' — '.$projectActivity->actividad->descripcion,
                            'services' => $projectActivity->asignacionesServicios->map(fn ($projectService): array => [
                                'id' => $projectService->id,
                                'title' => $projectService->servicio->nombre,
                            ])->values()->all(),
                        ];
                    })->values()->all(),
                ];
            })->values()->all()];
        })->all();
    }

    private function normalizeProjectFilter(Request $request): Collection
    {
        $user = $request->user();
        // Include assigned and historically visible projects without widening report visibility.
        $options = Proyecto::query()
            ->when(! $user->isAdministrator(), fn (Builder $projects) => $projects->where(function (Builder $available) use ($user): void {
                $available->whereIn('id', $user->projects()->select('proyectos.id'))
                    ->orWhereIn('id', $user->constrainVisibleReports(Report::query())->select('reports.proyecto_id'));
            }))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre_alias', 'descripcion']);
        $request->merge(['project_ids' => $request->input('project_ids') === '' ? [] : ($request->input('project_ids') ?? [])]);
        $data = $request->validate([
            'project_ids' => ['array', 'list', 'max:1000'],
            'project_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::in($options->pluck('id')->all())],
        ], ['project_ids.*.in' => 'Seleccione un proyecto disponible para su usuario.']);
        $request->merge(['project_ids' => array_map('intval', $data['project_ids'])]);

        return $options;
    }

    private function normalizeStateFilter(Request $request): void
    {
        // Keep old links with a single state_id compatible with the multiple selector.
        $states = $request->input('state_id');
        $request->merge(['state_id' => is_array($states) ? $states : (($states === null || $states === '') ? [] : [$states])]);
        $data = $request->validate([
            'state_id' => ['array', 'list', 'max:100'],
            'state_id.*' => ['required', 'integer', 'min:1'],
        ]);
        $request->merge(['state_id' => array_values(array_unique(array_map('intval', $data['state_id'])))]);
    }

    private function filteredReports(Request $request): Builder
    {
        $query = Report::query();
        $request->user()->constrainVisibleReports($query);
        SummaryIndicatorFilter::apply($query, SummaryIndicatorFilter::selection($request));

        $reported = $request->input('reported');
        if ($reported === '1') {
            $query->whereHas('beneficiaries')
                ->whereDoesntHave('beneficiaries', fn (Builder $beneficiaries) => $beneficiaries->whereNull('reported_at'));
        }
        if ($reported === '0') {
            $query->whereHas('beneficiaries', fn (Builder $beneficiaries) => $beneficiaries->whereNull('reported_at'));
        }

        return $query
            ->when($request->input('project_ids'), fn (Builder $query, array $ids) => $query->whereIn('reports.proyecto_id', $ids))
            ->serviceAssignment($request->integer('servicio_actividad_id'))
            ->when($request->integer('user_id'), fn (Builder $query, int $userId) => $query->where('user_id', $userId))
            ->when($request->input('state_id'), fn (Builder $query, array $stateIds) => $query->whereIn('state_id', $stateIds))
            ->reportingPeriod($request->input('reporting_period'))
            ->when($request->input('from'), fn (Builder $query, string $from) => $query->whereDate('report_date', '>=', $from))
            ->when($request->input('to'), fn (Builder $query, string $to) => $query->whereDate('report_date', '<=', $to));
    }

    private function filteredBeneficiaries(Request $request): Builder
    {
        $reported = (string) $request->input('reported', '');
        $summaryIds = SummaryIndicatorFilter::selection($request);

        return Beneficiary::query()
            ->whereHas('report', function (Builder $reports) use ($request, $summaryIds): void {
                $request->user()->constrainVisibleReports($reports);
                $reports->when($request->input('project_ids'), fn (Builder $query, array $ids) => $query->whereIn('reports.proyecto_id', $ids));
                SummaryIndicatorFilter::apply($reports, $summaryIds);
                $reports->serviceAssignment($request->integer('servicio_actividad_id'))
                    ->when($request->integer('user_id'), fn (Builder $query, int $userId) => $query->where('user_id', $userId))
                    ->reportingPeriod($request->input('reporting_period'))
                    ->when($request->input('state_id'), fn (Builder $query, array $stateIds) => $query->whereIn('state_id', $stateIds))
                    ->when($request->input('from'), fn (Builder $query, string $from) => $query->whereDate('report_date', '>=', $from))
                    ->when($request->input('to'), fn (Builder $query, string $to) => $query->whereDate('report_date', '<=', $to));
            })
            ->when($reported === '1', fn (Builder $query) => $query->whereNotNull('reported_at'))
            ->when($reported === '0', fn (Builder $query) => $query->whereNull('reported_at'));
    }

    private function ensureVisible(Request $request, Report $report): void
    {
        abort_unless($request->user()->canViewReport($report), 403);
    }

    /** @param array<string, mixed> $data */
    /** Save only direct selections, in the same transaction as the principal. */
    private function saveAssociatedCopies(Request $request, Report $source, array $ids, array $people, bool $created): array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $links = DB::table('report_indicator_copies')->where('source_report_id', $source->id)->orderBy('indicator_assignment_id')->get();
        abort_if(!$created && $ids !== $links->pluck('indicator_assignment_id')->map(fn ($id) => (int) $id)->all(),
            409, 'Los indicadores asociados cambiaron. Inicie un nuevo registro para esta selección.');
        if (!$ids) return [];

        $principal = \App\Models\IndicadorProyecto::lockForUpdate()->find($source->indicador_proyecto_id);
        $allowed = $principal?->indicadoresAsociados()->pluck('indicador_proyecto.id') ?? collect();
        abort_unless(collect($ids)->diff($allowed)->isEmpty(), 409, 'La configuración de asociados cambió. Recargue el formulario.');
        $assignments = \App\Models\IndicadorProyecto::with('asignacionSector')->whereIn('id', $ids)->get()->keyBy('id');
        $copies = [];
        foreach ($ids as $id) {
            $assignment = $assignments->get($id);
            // Newly created models retain FormData IDs as strings until reloaded.
            abort_unless($assignment && $assignment->estatus && $assignment->asignacionSector
                && (int) $assignment->proyecto_id === (int) $source->proyecto_id, 409, 'Un indicador asociado dejó de estar disponible. Recargue el formulario.');
            $headers = array_merge($source->getAttributes(), [
                'report_date' => $source->report_date->format('Y-m-d'),
                'indicador_proyecto_id' => $id,
                'sector_id' => $assignment->asignacionSector->sector_id,
                'actividad_indicador_id' => null, 'activity_id' => null,
            ]);
            if ($created) {
                $copy = $source->replicate()->setRelations([]);
                $copy->forceFill(array_intersect_key($headers, array_flip([
                    'indicador_proyecto_id', 'sector_id', 'actividad_indicador_id', 'activity_id',
                ])));
                $copy->save();
                DB::table('report_indicator_copies')->insert([
                    'source_report_id' => $source->id, 'indicator_assignment_id' => $id, 'target_report_id' => $copy->id,
                ]);
            } else {
                $copy = Report::lockForUpdate()->find($links->firstWhere('indicator_assignment_id', $id)?->target_report_id);
                abort_unless($copy, 409, 'Se eliminó un registro asociado. Inicie un nuevo registro.');
                if ($request->routeIs('reports.continue-beneficiary')) {
                    app(ReportContinuation::class)->assertAllowed($request->user(), $copy, true);
                } else {
                    $this->ensureEditable($request, $copy);
                }
                abort_unless($this->headersMatch($copy, $headers) && $copy->reporting_period === $source->reporting_period,
                    409, 'Se modificó un registro asociado. Inicie un nuevo registro.');
            }
            $copy->beneficiaries()->createMany($people);
            $this->syncBeneficiarySummary($copy);
            $this->storeEvidence($copy, $request);
            $copies[] = ['id' => $copy->id, 'indicator_id' => $id, 'url' => route('reports.show', $copy)];
        }

        return $copies;
    }

    private function headersMatch(Report $report, array $data, array $serviceIds = []): bool
    {
        $fields = [
            'report_date', 'reporter_first_name', 'reporter_last_name', 'reporter_email',
            'organization', 'other_organization', 'state_id', 'municipality_id', 'parish_id',
            'installation_type', 'place_name', 'proyecto_id', 'indicador_proyecto_id', 'actividad_indicador_id', 'sector_id', 'activity_id',
        ];

        foreach ($fields as $field) {
            // Project forms send the project hierarchy, not its legacy catalog fields.
            if ($report->proyecto_id && in_array($field, ['sector_id', 'activity_id'], true) && !array_key_exists($field, $data)) {
                continue;
            }
            $current = $field === 'report_date' ? $report->report_date->format('Y-m-d') : $report->getAttribute($field);
            if ($this->headerValue($current) !== $this->headerValue($data[$field] ?? null)) {
                return false;
            }
        }

        $currentServiceIds = $report->serviciosActividad()->pluck('servicio_actividad.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $incomingServiceIds = collect($serviceIds)->map(fn ($id) => (int) $id)->sort()->values()->all();

        if ($currentServiceIds !== $incomingServiceIds) {
            return false;
        }

        return true;
    }

    private function headerValue(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function ensureEditable(Request $request, Report $report, string $permission = 'editar registros'): void
    {
        abort_unless(
            $request->user()->can($permission) && $request->user()->canManageGroupReport($report),
            403
        );
        abort_if($report->status === 'reviewed', 409, 'No se puede modificar un registro revisado.');
        ReportPeriod::assertOpen($report->reporting_period, !$request->isMethodSafe());
    }

    private function storeEvidence(Report $report, Request $request): void
    {
        foreach ([1, 2, 3] as $slot) {
            $file = $request->file("evidence_{$slot}");
            if (! $file) {
                continue;
            }

            $filename = Str::uuid().'.'.$file->getClientOriginalExtension();
            $path = Storage::disk('local')->putFileAs("reports/{$report->id}", $file, $filename);
            $existing = $report->evidences()->where('slot', $slot)->first();

            if ($existing) {
                Storage::disk('local')->delete($existing->path);
                $existing->update([
                    'original_name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'size' => $file->getSize(),
                ]);

                continue;
            }

            $report->evidences()->create([
                'slot' => $slot,
                'original_name' => $file->getClientOriginalName(),
                'path' => $path,
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function syncBeneficiarySummary(Report $report): array
    {
        $beneficiaries = $report->beneficiaries()->get()->map(fn (Beneficiary $beneficiary) => $beneficiary->only([
            'full_name', 'age', 'sex', 'national_id', 'phone', 'disability', 'ethnicity', 'pregnant_lactating', 'is_recurrent',
        ]))->all();
        $summary = $this->beneficiarySummary($beneficiaries);

        $report->update([
            'total_beneficiaries' => $summary['total'],
            'recurrence_status' => $summary['recurrence_status'],
            'beneficiary_breakdown' => $summary['breakdown'],
            'people_with_disabilities' => $summary['people_with_disabilities'],
            'indigenous_people' => $summary['indigenous_people'],
            'pregnant_or_lactating_women' => $summary['pregnant_or_lactating_women'],
        ]);

        return $summary;
    }

    /** @return array<string, mixed> */
    private function emptyBeneficiarySummary(): array
    {
        return [
            'total' => 0,
            'recurrence_status' => 'no_recurrente',
            'people_with_disabilities' => 0,
            'indigenous_people' => 0,
            'pregnant_or_lactating_women' => 0,
            'breakdown' => ['source' => 'individual', 'by_sex' => [], 'by_age_range' => []],
        ];
    }

    /** @param array<int, array<string, mixed>> $beneficiaries */
    private function beneficiarySummary(array $beneficiaries): array
    {
        $total = count($beneficiaries);
        $recurrent = collect($beneficiaries)->filter(fn (array $beneficiary) => (bool) $beneficiary['is_recurrent'])->count();

        return [
            'total' => $total,
            'recurrence_status' => $recurrent === $total ? 'recurrente' : ($recurrent === 0 ? 'no_recurrente' : 'mixto'),
            'people_with_disabilities' => collect($beneficiaries)->filter(fn (array $beneficiary) => filled($beneficiary['disability'] ?? null) && $beneficiary['disability'] !== 'Ninguna')->count(),
            'indigenous_people' => collect($beneficiaries)->filter(fn (array $beneficiary) => filled($beneficiary['ethnicity'] ?? null) && $beneficiary['ethnicity'] !== 'Ninguna')->count(),
            'pregnant_or_lactating_women' => collect($beneficiaries)->where('pregnant_lactating', 'Sí')->count(),
            'breakdown' => [
                'source' => 'individual',
                'by_sex' => array_count_values(array_column($beneficiaries, 'sex')),
                'by_age_range' => [
                    '0_5' => collect($beneficiaries)->whereBetween('age', [0, 5])->count(),
                    '6_11' => collect($beneficiaries)->whereBetween('age', [6, 11])->count(),
                    '12_17' => collect($beneficiaries)->whereBetween('age', [12, 17])->count(),
                    '18_59' => collect($beneficiaries)->whereBetween('age', [18, 59])->count(),
                    '60_plus' => collect($beneficiaries)->where('age', '>=', 60)->count(),
                ],
            ],
        ];
    }
}
