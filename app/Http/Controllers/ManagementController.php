<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConfigureScreeningRequest;
use App\Http\Requests\StoreCallRequest;
use App\Http\Requests\UpdateAcademicProfileRequest;
use App\Models\Acta;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\RecruitmentCall;
use App\Models\User;
use App\Models\Vacancy;
use App\Services\ActaService;
use App\Services\ApplicantScreening;
use App\Services\NombramientoRubric;
use App\Services\ProfileRegistryLookup;
use App\Services\RecruitmentProcess;
use App\Services\VacancyEvaluationWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ManagementController extends Controller
{
    public function dashboard(Request $request): Response
    {
        $user = $request->user();
        if ($user->role === 'postulante') {
            return Inertia::render('Dashboard', ['applications' => $user->applications()->with('vacancy', 'recruitmentCall')->latest('id')->get()->map(VacancyEvaluationWorkflow::applicantView(...))]);
        }
        $applications = Application::whereNotNull('submitted_at');
        $calls = RecruitmentCall::query();
        $vacancies = Vacancy::query();
        if ($user->role === 'jurado') {
            $applications->whereHas('vacancy.titularJurors', fn ($q) => $q->where('users.id', $user->id));
            $calls->whereHas('vacancies.titularJurors', fn ($q) => $q->where('users.id', $user->id));
            $vacancies->whereHas('titularJurors', fn ($q) => $q->where('users.id', $user->id));
        }

        return Inertia::render('Dashboard', [
            'stats' => [
                'calls' => (clone $calls)->count(),
                'vacancies' => $vacancies->count(),
                'applications' => (clone $applications)->count(),
                'pending' => (clone $applications)->where('status', 'RECIBIDA')->count(),
            ],
            'applications' => $applications->with('vacancy', 'recruitmentCall', 'user:id,name')->latest('submitted_at')->orderByDesc('id')->limit(6)->get(),
            'events' => $user->isManager() ? AuditEvent::latest('id')->limit(6)->get() : [],
            'calls' => $calls->withCount([
                'vacancies' => fn ($query) => $query->when($user->role === 'jurado', fn ($query) => $query->whereHas('titularJurors', fn ($query) => $query->where('users.id', $user->id))),
                'applications' => fn ($query) => $query->whereNotNull('submitted_at')->when($user->role === 'jurado', fn ($query) => $query->whereHas('vacancy.titularJurors', fn ($query) => $query->where('users.id', $user->id))),
            ])->latest('id')->limit(4)->get(),
            'pendingActas' => $user->role === 'jurado'
                ? Acta::whereHas('vacancy.titularJurors', fn ($q) => $q->where('users.id', $user->id))
                    ->where('status', 'ABIERTA')
                    ->whereDoesntHave('signatures', fn ($q) => $q->where('user_id', $user->id))
                    ->with('vacancy:id,school,airhsp')
                    ->latest('id')
                    ->get()
                : [],
        ]);
    }

    public function calls(): Response
    {
        return Inertia::render('ManageCalls', ['calls' => RecruitmentCall::withCount('vacancies', 'applications')->latest('id')->get()]);
    }

    public function store(StoreCallRequest $request): RedirectResponse
    {
        $call = DB::transaction(function () use ($request) {
            $call = RecruitmentCall::create($request->callData());
            AuditEvent::record('CONVOCATORIA_CREADA', $call);

            return $call;
        });

        return redirect()->route('management.vacancies.create', $call)->with('success', 'Convocatoria guardada como borrador. Completa la ficha de la primera plaza.');
    }

    public function show(RecruitmentCall $recruitmentCall): Response
    {
        $recruitmentCall->load('vacancies.jurors:id,name');
        $configuredVacancies = $recruitmentCall->vacancies->filter(VacancyEvaluationWorkflow::configured(...));
        $reviewed = in_array($recruitmentCall->status, ['EN_EVALUACION', 'FINALIZADA'], true) && $configuredVacancies->isNotEmpty()
            ? $recruitmentCall->applications()->whereIn('vacancy_id', $configuredVacancies->modelKeys())
                ->whereNotNull('submitted_at')->whereIn('status', ['EVALUADA', 'NO_APTO'])
                ->get(['id', 'vacancy_id', 'reference', 'status', 'evaluation_outcome'])
                ->sort(function (Application $a, Application $b): int {
                    $scoreCompare = ($b->evaluation_outcome['final'] ?? -1) <=> ($a->evaluation_outcome['final'] ?? -1);
                    if ($scoreCompare !== 0) {
                        return $scoreCompare;
                    }

                    return ((int) ($b->evaluation_outcome['has_doctor'] ?? false)) <=> ((int) ($a->evaluation_outcome['has_doctor'] ?? false));
                })
                ->groupBy('vacancy_id')
                ->map(function ($group) {
                    $qualifying = $group->filter(fn (Application $app): bool => ($app->evaluation_outcome['final'] ?? null) !== null && ($app->evaluation_outcome['stage'] ?? null) === 'SUPERA_MINIMOS');
                    $topScore = $qualifying->max(fn (Application $app) => $app->evaluation_outcome['final']);
                    $topTied = $topScore !== null ? $qualifying->filter(fn (Application $app): bool => ($app->evaluation_outcome['final'] ?? null) === $topScore) : collect();
                    $doctorWinners = $topTied->filter(fn (Application $app): bool => (bool) ($app->evaluation_outcome['has_doctor'] ?? false));

                    return $group->values()->map(function (Application $application) use ($topScore, $topTied, $doctorWinners): array {
                        $score = $application->evaluation_outcome['final'] ?? null;
                        $hasDoctor = (bool) ($application->evaluation_outcome['has_doctor'] ?? false);
                        $isTop = $topScore !== null && $score === $topScore;
                        $winner = false;
                        $tieBreaker = null;
                        if ($isTop) {
                            if ($topTied->count() === 1) {
                                $winner = true;
                            } elseif ($doctorWinners->count() === 1) {
                                $winner = $hasDoctor;
                                $tieBreaker = 'doctor';
                            } else {
                                $tieBreaker = 'pending';
                            }
                        }

                        return [
                            'id' => $application->id,
                            'reference' => $application->reference,
                            'result' => $application->evaluation_outcome['stage'] ?? $application->status,
                            'external' => $application->evaluation_outcome['external'] ?? null,
                            'internal' => $application->evaluation_outcome['internal'] ?? null,
                            'bonus' => $application->evaluation_outcome['bonus'] ?? 0,
                            'has_doctor' => $hasDoctor,
                            'winner' => $winner,
                            'tie_breaker' => $tieBreaker,
                            'score' => $score,
                        ];
                    });
                })
            : [];

        return Inertia::render('ManageCall', [
            'call' => $recruitmentCall,
            'jurors' => User::where('role', 'jurado')->get(['id', 'name', 'email']),
            'configuredExternalVacancyIds' => $recruitmentCall->vacancies
                ->filter(fn (Vacancy $vacancy): bool => $vacancy->external_evaluation !== null)
                ->values()
                ->modelKeys(),
            'configuredInternalVacancyIds' => $recruitmentCall->vacancies
                ->filter(fn (Vacancy $vacancy): bool => $vacancy->internal_evaluation !== null)
                ->values()
                ->modelKeys(),
            'publishedStages' => $recruitmentCall->vacancies->mapWithKeys(fn (Vacancy $vacancy): array => [
                $vacancy->id => array_keys($vacancy->stage_publications ?? []),
            ]),
            'actas' => $recruitmentCall->vacancies->load('actas.signatures')->mapWithKeys(function (Vacancy $vacancy): array {
                return [$vacancy->id => $vacancy->actas->map(fn (Acta $acta): array => app(ActaService::class)->status($acta))->values()->all()];
            }),
            'recusals' => $recruitmentCall->vacancies->load('recusals.juror:id,name')->mapWithKeys(fn (Vacancy $vacancy): array => [$vacancy->id => $vacancy->recusals->values()->all()]),
            'reviewed' => $reviewed,
        ]);
    }

    public function edit(RecruitmentCall $recruitmentCall): Response
    {
        abort_unless($recruitmentCall->status === 'BORRADOR', 409);

        return Inertia::render('CallForm', [
            'call' => $recruitmentCall,
            'hasVacancies' => $recruitmentCall->vacancies()->exists(),
            'nombramientoTemplate' => $recruitmentCall->evaluation_template ?? NombramientoRubric::template(),
            'standardSchedule' => RecruitmentProcess::standardSchedule(),
        ]);
    }

    public function update(StoreCallRequest $request, RecruitmentCall $recruitmentCall): RedirectResponse
    {
        DB::transaction(function () use ($request, $recruitmentCall) {
            $call = RecruitmentCall::lockForUpdate()->findOrFail($recruitmentCall->id);
            abort_unless($call->status === 'BORRADOR', 409);
            $data = $request->callData($call->evaluation_template);
            if ($call->modality !== $data['modality'] && $call->vacancies()->exists()) {
                throw ValidationException::withMessages(['modality' => 'La modalidad queda definida al crear la primera plaza.']);
            }
            $call->update([...$data, 'rules_approved' => false]);
            AuditEvent::record('CONVOCATORIA_EDITADA', $call);
        });

        return redirect()->route('management.calls.show', $recruitmentCall)->with('success', 'Configuración guardada.');
    }

    public function configureScreening(ConfigureScreeningRequest $request, Vacancy $vacancy): RedirectResponse
    {
        DB::transaction(function () use ($request, $vacancy) {
            $call = RecruitmentCall::lockForUpdate()->findOrFail($vacancy->recruitment_call_id);
            abort_unless($call->status === 'BORRADOR', 409);
            $vacancy->update($request->validated());
            AuditEvent::record('FORMULARIO_CONFIGURADO', $vacancy);
        });

        return back()->with('success', 'Reglas del formulario guardadas. Se congelarán al publicar.');
    }

    public function assign(Request $request, Vacancy $vacancy): RedirectResponse
    {
        $data = $request->validate([
            'jurors' => ['required', 'array', 'min:1', 'max:5'],
            'jurors.*' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')->where('role', 'jurado')],
            'accesitario' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'jurado')],
        ]);
        DB::transaction(function () use ($vacancy, $data) {
            $call = RecruitmentCall::lockForUpdate()->findOrFail($vacancy->recruitment_call_id);
            $titularIds = array_map('intval', $data['jurors']);
            $replacementId = isset($data['accesitario']) ? (int) $data['accesitario'] : null;
            abort_unless(in_array($call->status, ['BORRADOR', 'PUBLICADA'], true), 409);
            abort_if($call->applications()->whereNotNull('submitted_at')->exists(), 409, 'La comisión no se puede cambiar después de recibir expedientes.');
            if (($call->evaluation_template || VacancyEvaluationWorkflow::configured($vacancy)) && $call->status === 'PUBLICADA' && count($titularIds) !== 3) {
                throw ValidationException::withMessages(['jurors' => 'Esta convocatoria requiere tres jurados titulares por plaza.']);
            }
            if ($replacementId !== null && in_array($replacementId, $titularIds, true)) {
                throw ValidationException::withMessages(['accesitario' => 'El accesitario no puede ser también jurado titular de la misma plaza.']);
            }
            $assignments = collect($titularIds)->mapWithKeys(fn (int $id): array => [$id => ['role' => 'titular']])->all();
            if ($replacementId !== null) {
                $assignments[$replacementId] = ['role' => 'accesitario'];
            }
            $vacancy->jurors()->sync($assignments);
            AuditEvent::record('JURADO_ASIGNADO', $vacancy, ['jurors' => $titularIds, 'accesitario' => $replacementId]);
        });

        return back()->with('success', 'Comisión asignada.');
    }

    public function closeDemo(RecruitmentCall $recruitmentCall): RedirectResponse
    {
        abort_unless(app()->environment('local') && config('recruitment.demo') && $recruitmentCall->is_demo, 404);
        DB::transaction(function () use ($recruitmentCall) {
            $call = RecruitmentCall::lockForUpdate()->findOrFail($recruitmentCall->id);
            abort_unless($call->status === 'PUBLICADA', 409);
            $cutoff = now()->startOfSecond()->subSecond();
            if ($call->opens_at->gt($cutoff)) {
                throw ValidationException::withMessages(['status' => 'Espera a que comience la inscripción antes de cerrar la prueba.']);
            }
            if ($call->closes_at->gt($cutoff)) {
                $call->closes_at = $cutoff;
            }
            $call->status = 'EN_EVALUACION';
            $call->save();
            AuditEvent::record('INSCRIPCION_DEMO_CERRADA', $call);
        });

        return back()->with('success', 'Inscripción de prueba cerrada. La revisión sigue el cronograma de cada plaza.');
    }

    public function destroy(RecruitmentCall $recruitmentCall): RedirectResponse
    {
        $call = RecruitmentCall::lockForUpdate()->findOrFail($recruitmentCall->id);
        abort_unless($call->status === 'BORRADOR', 409, 'Solo se pueden eliminar convocatorias en borrador.');
        abort_if($call->applications()->whereNotNull('submitted_at')->exists(), 409, 'La convocatoria tiene expedientes enviados y no se puede eliminar.');
        DB::transaction(fn () => $this->purgeCall($call));

        return redirect()->route('management.calls')->with('success', 'Convocatoria eliminada.');
    }

    public function cleanupDemo(): RedirectResponse
    {
        abort_unless(app()->environment('local') && config('recruitment.demo'), 404);
        $calls = RecruitmentCall::where('is_demo', true)->where('status', 'BORRADOR')->get();
        DB::transaction(function () use ($calls): void {
            foreach ($calls as $call) {
                $this->purgeCall(RecruitmentCall::lockForUpdate()->findOrFail($call->id));
            }
        });

        return back()->with('success', $calls->count() ? 'Se eliminaron '.$calls->count().' convocatorias de demostración en borrador.' : 'No hay borradores de demostración que limpiar.');
    }

    private function purgeCall(RecruitmentCall $call): void
    {
        $documentPaths = $call->applications()->with('documents')->get()
            ->flatMap(fn (Application $application) => $application->documents->pluck('path'))->all();
        $call->applications()->delete();
        $vacancies = $call->vacancies()->get();
        $attachedPaths = $vacancies->flatMap(fn (Vacancy $vacancy) => array_column($vacancy->attached_documents ?? [], 'path'))->all();
        if ($vacancyIds = $vacancies->modelKeys()) {
            DB::table('jury_assignments')->whereIn('vacancy_id', $vacancyIds)->delete();
            Vacancy::whereIn('id', $vacancyIds)->delete();
        }
        AuditEvent::record('CONVOCATORIA_ELIMINADA', $call, ['code' => $call->code]);
        $call->delete();
        DB::afterCommit(fn () => Storage::disk('local')->delete([...$documentPaths, ...$attachedPaths]));
    }

    public function transition(Request $request, RecruitmentCall $recruitmentCall): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['PUBLICADA', 'EN_EVALUACION', 'FINALIZADA', 'ARCHIVADA'])]]);
        DB::transaction(function () use ($recruitmentCall, $data) {
            $call = RecruitmentCall::lockForUpdate()->findOrFail($recruitmentCall->id);
            $next = ['BORRADOR' => 'PUBLICADA', 'PUBLICADA' => 'EN_EVALUACION', 'EN_EVALUACION' => 'FINALIZADA', 'FINALIZADA' => 'ARCHIVADA'];
            if (($next[$call->status] ?? null) !== $data['status']) {
                throw ValidationException::withMessages(['status' => 'La transición de etapa no es válida.']);
            }
            if ($data['status'] === 'PUBLICADA') {
                $vacancies = $call->vacancies()->withCount('titularJurors')->get();
                $requiresVacancyRubrics = ! $call->rubric || $vacancies->contains(
                    fn (Vacancy $vacancy): bool => $vacancy->external_evaluation !== null || $vacancy->internal_evaluation !== null
                );
                if (! $call->is_demo && ! config('recruitment.allow_official')) {
                    throw ValidationException::withMessages(['status' => 'La publicación de procesos oficiales requiere habilitar RECRUITMENT_ALLOW_OFFICIAL y validar la normativa con la universidad.']);
                }
                if ($vacancies->isEmpty()) {
                    throw ValidationException::withMessages(['status' => 'Añade al menos una plaza y asigna jurados a todas las plazas.']);
                }
                $publicationErrors = [];
                foreach ($vacancies as $vacancy) {
                    $path = 'vacancies.'.$vacancy->id.'.';
                    $name = $vacancy->school.' (AIRHSP '.$vacancy->airhsp.')';
                    $titularCount = $vacancy->titular_jurors_count;
                    if ($requiresVacancyRubrics || $call->evaluation_template) {
                        if ($titularCount !== 3) {
                            $publicationErrors[$path.'jury'] = $name.' tiene '.$titularCount.' titulares guardados. Se requieren exactamente 3.';
                        }
                    } elseif ($titularCount === 0) {
                        $publicationErrors[$path.'jury'] = $name.' requiere al menos un jurado titular.';
                    }
                    if ($requiresVacancyRubrics) {
                        if ($vacancy->external_evaluation === null) {
                            $publicationErrors[$path.'external_rubric'] = $name.' requiere guardar la rúbrica de aspectos externos.';
                        }
                        if ($vacancy->internal_evaluation === null) {
                            $publicationErrors[$path.'internal_rubric'] = $name.' requiere guardar la rúbrica de aspectos internos.';
                        }
                        $hasAptitude = ($vacancy->screening_rules['enabled'] ?? false) || collect(ApplicantScreening::configuredRequirements($vacancy))
                            ->contains(fn (array $requirement): bool => $requirement['required'] && ! ApplicantScreening::isSyllabus($requirement['key']) && $requirement['key'] !== 'bonificacion_discapacidad');
                        if (! $hasAptitude) {
                            $publicationErrors[$path.'aptitude'] = $name.' requiere un sustento obligatorio de aptitud o la comprobación de Datos y perfil.';
                        }
                        foreach (VacancyEvaluationWorkflow::calendarErrors($vacancy->schedule ?? [], $call->closes_at) as $key => $message) {
                            $publicationErrors[$path.$key] = $name.': '.$message;
                        }
                    }
                }
                if ($call->closes_at->isPast()) {
                    $publicationErrors['status'] = 'La fecha de cierre ya pasó. Edita el cronograma antes de publicar.';
                }
                if ($publicationErrors) {
                    throw ValidationException::withMessages($publicationErrors);
                }
                $missingRequirements = $call->vacancies()->whereNotNull('professional_profile')
                    ->whereJsonLength('requirements', 0)
                    ->get(['screening_rules'])
                    ->contains(fn (Vacancy $vacancy): bool => ! ($vacancy->screening_rules['enabled'] ?? false));
                if ($missingRequirements) {
                    throw ValidationException::withMessages(['status' => 'Configura los requisitos de postulación de cada ficha nueva antes de publicar.']);
                }
            }
            if ($data['status'] === 'EN_EVALUACION' && now()->startOfSecond()->lte($call->closes_at)) {
                throw ValidationException::withMessages(['status' => 'La inscripción debe haber cerrado antes de comenzar la evaluación.']);
            }
            if ($data['status'] === 'FINALIZADA') {
                if ($call->vacancies()->get()->contains(fn (Vacancy $vacancy): bool => VacancyEvaluationWorkflow::configured($vacancy)
                    && (! isset($vacancy->stage_publications['external']) || ! VacancyEvaluationWorkflow::phaseEnded($vacancy, 'internal')))) {
                    throw ValidationException::withMessages(['status' => 'Publica los resultados externos y espera el cierre de la ventana interna de todas las plazas.']);
                }
                if ($call->applications()->whereNotNull('submitted_at')->whereNotIn('status', ['EVALUADA', 'NO_APTO'])->exists()) {
                    throw ValidationException::withMessages(['status' => 'Hay expedientes pendientes de revisión o de calificaciones del jurado.']);
                }
                $call->results_published_at = now();
                foreach ($call->vacancies()->get() as $vacancy) {
                    $finalRows = $vacancy->applications()->whereNotNull('submitted_at')->get()
                        ->map(fn (Application $application): array => [
                            'reference' => $application->reference,
                            'result' => $application->evaluation_outcome['stage'] ?? $application->status,
                            'score' => $application->evaluation_outcome['final'] ?? null,
                        ])->values()->all();
                    app(ActaService::class)->generate($vacancy, 'final', [
                        'vacancy' => $vacancy->school,
                        'stage' => 'final',
                        'published_at' => now()->toIso8601String(),
                        'rows' => $finalRows,
                    ]);
                }
            }
            $before = $call->status;
            $call->status = $data['status'];
            $call->save();
            AuditEvent::record('ETAPA_CAMBIADA', $call, ['from' => $before, 'to' => $call->status]);
        });

        return back()->with('success', 'Etapa actualizada correctamente.');
    }

    public function applications(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'call' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['RECIBIDA', 'APTO', 'NO_APTO', 'EVALUADA'])],
            'sort' => ['nullable', Rule::in(['score', 'recent'])],
        ]);
        $user = $request->user();
        $query = Application::whereNotNull('submitted_at')->with('user:id,name,email', 'vacancy', 'recruitmentCall');
        $calls = RecruitmentCall::where('status', '!=', 'BORRADOR');
        if ($user->role === 'jurado') {
            $query->whereHas('vacancy.titularJurors', fn ($q) => $q->where('users.id', $user->id));
            $calls->whereHas('vacancies.titularJurors', fn ($q) => $q->where('users.id', $user->id));
        }
        if (! empty($filters['call'])) {
            $query->where('recruitment_call_id', $filters['call']);
        }
        if (! empty($filters['q'])) {
            $term = $filters['q'];
            $query->where(fn ($q) => $q->where('reference', 'like', "%{$term}%")->orWhereHas('user', fn ($q) => $q->where('name', 'like', "%{$term}%")));
        }

        $stats = [
            'total' => (clone $query)->count(),
            'recibida' => (clone $query)->where('status', 'RECIBIDA')->count(),
            'apto' => (clone $query)->where('status', 'APTO')->count(),
            'no_apto' => (clone $query)->where('status', 'NO_APTO')->count(),
            'evaluada' => (clone $query)->where('status', 'EVALUADA')->count(),
        ];

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (($filters['sort'] ?? 'score') === 'score') {
            $query->orderByDesc('declared_score');
        }

        return Inertia::render('ReviewList', [
            'applications' => $query->latest('submitted_at')->orderByDesc('id')->paginate(15)->withQueryString(),
            'calls' => $calls->latest('id')->get(['id', 'code', 'title']),
            'filters' => $filters,
            'stats' => $stats,
        ]);
    }

    public function users(): Response
    {
        return Inertia::render('Users', ['users' => User::orderBy('name')->paginate(20)]);
    }

    public function createUser(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'email' => ['required', 'email', 'max:150', 'unique:users'], 'role' => ['required', Rule::in(['administrador', 'gestor', 'jurado'])], 'password' => ['required', Password::min(12)->letters()->numbers()->symbols()]]);
        DB::transaction(function () use ($data) {
            $user = User::create(collect($data)->except('role')->all());
            $user->forceFill(['role' => $data['role']])->save();
            AuditEvent::record('USUARIO_CREADO', $user, ['role' => $user->role]);
        });

        return back()->with('success', 'Usuario creado. Entrega su contraseña inicial por un canal seguro.');
    }

    public function audit(): Response
    {
        return Inertia::render('Audit', ['events' => AuditEvent::latest()->paginate(30)]);
    }

    public function profile(Request $request, ProfileRegistryLookup $registry): Response
    {
        return Inertia::render('Profile', [
            'registrySources' => $registry->sources($request),
            'academicCredentials' => $request->user()->role === 'postulante'
                ? ($request->user()->academic_credentials ?? [])
                : null,
            'credentialDateLimit' => now()->toDateString(),
        ]);
    }

    public function updateAcademicProfile(UpdateAcademicProfileRequest $request): RedirectResponse
    {
        $request->user()->update(['academic_credentials' => $request->validated('credentials')]);

        return back()->with('success', 'Formación guardada en tu perfil. Puedes copiarla a una postulación en borrador.');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'phone' => ['required', 'regex:/^[0-9+ ()-]{7,20}$/'], 'document_number' => ['required', 'digits:8', Rule::unique('users')->ignore($request->user()->id)]]);
        $request->user()->update($data);

        return back()->with('success', 'Perfil actualizado. Los datos de los expedientes enviados se conservan en su cargo.');
    }
}
