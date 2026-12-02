<?php

namespace App\Http\Controllers;

use App\Models\RecruitmentCall;
use App\Models\Vacancy;
use App\Services\ApplicantScreening;
use App\Services\VacancyEvaluationWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PortalController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'faculty' => ['nullable', 'string', 'max:180'], 'status' => ['nullable', 'in:abiertas,cerradas,todas']]);
        $query = Vacancy::query()->with('recruitmentCall')->whereHas('recruitmentCall', fn ($q) => $q->publiclyVisible());
        if (! empty($filters['q'])) {
            $term = $filters['q'];
            $query->where(fn ($q) => $q->where('school', 'like', "%{$term}%")->orWhere('airhsp', 'like', "%{$term}%")->orWhere('faculty', 'like', "%{$term}%")->orWhereHas('recruitmentCall', fn ($call) => $call->where('title', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%")));
        }
        if (! empty($filters['faculty'])) {
            $query->where('faculty', $filters['faculty']);
        }
        if (($filters['status'] ?? 'abiertas') === 'abiertas') {
            $query->whereHas('recruitmentCall', fn ($q) => $q->inDisclosure());
        }
        if (($filters['status'] ?? 'abiertas') === 'cerradas') {
            $query->whereDoesntHave('recruitmentCall', fn ($q) => $q->inDisclosure());
        }

        $publishedVacancies = Vacancy::whereHas('recruitmentCall', fn ($q) => $q->publiclyVisible());
        $open = RecruitmentCall::publiclyVisible()->where('status', 'PUBLICADA')
            ->where('opens_at', '<=', now())->where('closes_at', '>=', now()->startOfSecond());

        return Inertia::render('Portal', [
            'vacancies' => $query->orderByDesc('id')->paginate(8)->withQueryString(),
            'filters' => $filters,
            'faculties' => (clone $publishedVacancies)->distinct()->orderBy('faculty')->pluck('faculty'),
            'stats' => [
                'open' => $open->count(),
                'vacancies' => Vacancy::whereIn('recruitment_call_id', $open->select('id'))->count(),
                'faculties' => $publishedVacancies->distinct()->count('faculty'),
            ],
        ]);
    }

    public function show(Request $request, Vacancy $vacancy): Response
    {
        $vacancy->load('recruitmentCall');
        abort_unless($vacancy->recruitmentCall->isPubliclyVisible(), 404);

        $application = $request->user()?->role === 'postulante'
            ? $request->user()->applications()->where('recruitment_call_id', $vacancy->recruitment_call_id)->first(['id', 'vacancy_id', 'submitted_at']) : null;

        return Inertia::render('Vacancy', [
            'vacancy' => $vacancy,
            'stagePublications' => $vacancy->stage_publications ?? [],
            'rubricSummary' => VacancyEvaluationWorkflow::rubricSummary($vacancy),
            'applicationRequirements' => ApplicantScreening::groupVacancyRequirements($vacancy),
            'ownApplication' => $application,
        ]);
    }

    public function vacancyDocument(Request $request, Vacancy $vacancy, string $document): StreamedResponse
    {
        abort_unless($vacancy->recruitmentCall->isPubliclyVisible() || $request->user()?->isManager(), 404);
        $attachment = collect($vacancy->attached_documents)->firstWhere('id', $document);
        $disk = Storage::disk('local');
        abort_unless($attachment && $disk->exists($attachment['path']), 404);

        return $disk->response($attachment['path'], $attachment['name'].'.pdf', [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function call(RecruitmentCall $recruitmentCall): Response
    {
        abort_unless($recruitmentCall->isPubliclyVisible(), 404);

        return Inertia::render('Call', ['call' => $recruitmentCall->load('vacancies')]);
    }

    public function results(Request $request): Response
    {
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:1900,9999']])['year'] ?? null;
        $published = $this->publishedResults();
        $years = (clone $published)->orderByDesc('results_published_at')->get(['results_published_at'])
            ->map(fn (RecruitmentCall $call): int => $call->results_published_at->year)->unique()->values();
        $calls = $published->when($year, fn (Builder $query) => $query->whereYear('results_published_at', $year))
            ->with(['vacancies.applications' => fn ($query) => $query->whereNotNull('submitted_at')->with('evaluations')])
            ->latest('results_published_at')->orderByDesc('id')->get();

        return Inertia::render('Results', [
            'calls' => $calls->map($this->resultData(...)),
            'years' => $years,
            'year' => $year === null ? null : (int) $year,
        ]);
    }

    public function downloadResults(RecruitmentCall $recruitmentCall): StreamedResponse
    {
        $call = $this->publishedResults()->findOrFail($recruitmentCall->id);
        $data = $this->resultData($call);

        return response()->streamDownload(function () use ($call, $data): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Convocatoria', 'Fecha de publicación (Perú)', 'Tipo de proceso', 'Escuela profesional', 'AIRHSP', 'Expediente', 'Estado', 'Aspectos externos', 'Aspectos internos', 'Puntaje final', 'Resultado', 'Desempate'], ';', '"', '');
            foreach ($data['vacancies'] as $vacancy) {
                foreach ($vacancy['rows'] ?: [null] as $row) {
                    $columns = [
                        $call->title,
                        $call->results_published_at->format('d/m/Y H:i'),
                        $call->is_demo ? 'Demostración' : 'Institucional',
                        $vacancy['school'],
                        $vacancy['airhsp'],
                        $row['reference'] ?? '',
                        match ($row['status'] ?? null) {
                            'NO_APTO' => 'No apto',
                            'EVALUADA' => 'Evaluada',
                            null => 'Sin expedientes recibidos',
                            default => $row['status'],
                        },
                        $row['outcome']['external'] ?? '',
                        $row['outcome']['internal'] ?? '',
                        $row['score'] ?? '',
                        match (true) {
                            $vacancy['by_vacancy'] && ($row['winner'] ?? false) => 'Ganador',
                            ($row['outcome']['stage'] ?? null) === 'SUPERA_MINIMOS' => 'Supera los mínimos',
                            ($row['outcome']['stage'] ?? null) === 'NO_SUPERA_EXTERNA' => 'No supera el mínimo externo',
                            ($row['outcome']['stage'] ?? null) === 'NO_SUPERA_INTERNA' => 'No supera el mínimo interno',
                            ($row['outcome']['stage'] ?? null) === 'NO_SUPERA_TOTAL' => 'No supera el mínimo total',
                            default => '',
                        },
                        match ($row['tie_breaker'] ?? null) {
                            'doctor' => 'Grado de Doctor',
                            'pending' => 'Pendiente de la comisión',
                            default => '',
                        },
                    ];
                    $columns = array_map(fn ($value) => is_string($value) && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u', $value) ? "'".$value : $value, $columns);
                    fputcsv($output, $columns, ';', '"', '');
                }
            }
            fclose($output);
        }, "resultados-convocatoria-{$call->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function publishedResults(): Builder
    {
        return RecruitmentCall::publiclyVisible()->whereNotNull('results_published_at')
            ->whereIn('status', ['FINALIZADA', 'ARCHIVADA']);
    }

    private function resultData(RecruitmentCall $call): array
    {
        $call->loadMissing(['vacancies.applications' => fn ($query) => $query->whereNotNull('submitted_at')->with('evaluations')]);

        return [
            'id' => $call->id,
            'title' => $call->title,
            'is_demo' => $call->is_demo,
            'evaluation_mode' => $call->evaluation_mode,
            'published_at' => $call->results_published_at,
            'vacancies' => $call->vacancies->map(function ($vacancy) use ($call) {
                $byVacancy = VacancyEvaluationWorkflow::configured($vacancy);
                $rows = $vacancy->applications->map(fn ($application) => [
                    'reference' => $application->reference,
                    'status' => $application->status,
                    'outcome' => $byVacancy
                        ? [
                            'stage' => $application->evaluation_outcome['stage'] ?? null,
                            'external' => $application->evaluation_outcome['external'] ?? null,
                            'internal' => $application->evaluation_outcome['internal'] ?? null,
                            'total' => $application->evaluation_outcome['total'] ?? null,
                            'has_doctor' => (bool) ($application->evaluation_outcome['has_doctor'] ?? false),
                        ]
                        : $application->evaluation_outcome,
                    'score' => $byVacancy
                        ? ($application->evaluation_outcome['final'] ?? null)
                        : ($call->evaluation_template
                        ? ($application->evaluation_outcome['total'] ?? null)
                        : ($application->status === 'EVALUADA' ? round((float) $application->evaluations->avg('total'), 3) : null)),
                ])->sort(function (array $a, array $b): int {
                    $scoreCompare = ($b['score'] ?? -1) <=> ($a['score'] ?? -1);
                    if ($scoreCompare !== 0) {
                        return $scoreCompare;
                    }

                    return ((int) ($b['outcome']['has_doctor'] ?? false)) <=> ((int) ($a['outcome']['has_doctor'] ?? false));
                })->values();

                $qualifying = $rows->filter(fn (array $row): bool => $row['score'] !== null && (! $byVacancy || ($row['outcome']['stage'] ?? null) === 'SUPERA_MINIMOS'));
                $topScore = $qualifying->max('score');
                $topTied = $topScore !== null ? $qualifying->filter(fn (array $row): bool => $row['score'] === $topScore) : collect();
                $doctorWinners = $topTied->filter(fn (array $row): bool => (bool) ($row['outcome']['has_doctor'] ?? false));

                $rows = $rows->map(function (array $row) use ($topScore, $topTied, $doctorWinners): array {
                    $isTop = $topScore !== null && $row['score'] === $topScore;
                    $winner = false;
                    $tieBreaker = null;
                    if ($isTop) {
                        if ($topTied->count() === 1) {
                            $winner = true;
                        } elseif ($doctorWinners->count() === 1) {
                            $winner = (bool) ($row['outcome']['has_doctor'] ?? false);
                            $tieBreaker = 'doctor';
                        } else {
                            $tieBreaker = 'pending';
                        }
                    }

                    return [
                        ...$row,
                        'winner' => $winner,
                        'tie_breaker' => $tieBreaker,
                    ];
                })->all();

                return [
                    'school' => $vacancy->school,
                    'airhsp' => $vacancy->airhsp,
                    'by_vacancy' => $byVacancy,
                    'rows' => $rows,
                ];
            }),
        ];
    }

    public function help(): Response
    {
        return Inertia::render('Help');
    }
}
