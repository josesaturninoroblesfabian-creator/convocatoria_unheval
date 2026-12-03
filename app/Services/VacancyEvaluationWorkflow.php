<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Vacancy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VacancyEvaluationWorkflow
{
    public const PHASES = ['aptitude', 'external', 'internal'];

    private const PHASE_LABELS = ['aptitude' => 'Revisión de aptitud', 'external' => 'Aspectos externos', 'internal' => 'Aspectos internos'];

    public static function configured(Vacancy $vacancy): bool
    {
        return $vacancy->external_evaluation !== null && $vacancy->internal_evaluation !== null;
    }

    public static function rubricSummary(Vacancy $vacancy): array
    {
        return array_map(fn (array $stage): array => [
            'minimum' => $stage['minimum'],
            'maximum' => $stage['maximum'],
            'rubrics' => array_map(fn (array $rubric): array => array_intersect_key(
                $rubric, array_flip(['key', 'name', 'max', 'guidance', 'items'])
            ), $stage['rubrics']),
        ], array_filter(['external' => $vacancy->external_evaluation, 'internal' => $vacancy->internal_evaluation]));
    }

    public static function template(Application $application): ?array
    {
        $vacancy = $application->vacancy;
        if (! self::configured($vacancy)) {
            return $application->recruitmentCall->evaluation_template;
        }

        $external = $vacancy->external_evaluation;
        $internal = $vacancy->internal_evaluation;

        return [
            'byVacancy' => true,
            'external' => array_map(fn (array $rubric): array => array_diff_key($rubric, ['items' => true]), $external['rubrics']),
            'internal' => $internal['rubrics'],
            'minimums' => [$vacancy->category => [
                'external' => $external['minimum'],
                'internal' => $internal['minimum'],
                'total' => round($external['minimum'] + $internal['minimum'], 2),
            ]],
        ];
    }

    public static function windows(Vacancy $vacancy): array
    {
        return collect($vacancy->schedule ?? [])->filter(fn (array $event): bool => ! empty($event['stage']))->keyBy('stage')->all();
    }

    public static function phaseOpen(Vacancy $vacancy, string $phase): bool
    {
        if (! self::configured($vacancy)) {
            return true;
        }

        $window = self::windows($vacancy)[$phase] ?? null;
        $prerequisite = match ($phase) {
            'external' => 'aptitude',
            'internal' => 'external',
            default => null,
        };

        return $window && ($prerequisite === null || isset($vacancy->stage_publications[$prerequisite])) && now()->betweenIncluded(
            CarbonImmutable::parse($window['starts_at']),
            CarbonImmutable::parse($window['ends_at']),
        );
    }

    public static function phaseEnded(Vacancy $vacancy, string $phase): bool
    {
        $endsAt = self::windows($vacancy)[$phase]['ends_at'] ?? null;

        return $endsAt !== null && now()->gt(CarbonImmutable::parse($endsAt));
    }

    public static function externalPassed(Application $application): bool
    {
        $sheet = $application->external_evaluation;
        if (! $sheet) {
            return false;
        }
        $titularCount = $application->vacancy->titular_jurors_count ?? $application->vacancy->titularJurors()->count();

        return $titularCount > 0 && count($sheet['confirmations']) >= $titularCount
            && $sheet['total'] >= $application->vacancy->external_evaluation['minimum'];
    }

    public static function calendarErrors(array $schedule, CarbonInterface $closesAt, bool $requireAll = true): array
    {
        $windows = [];
        foreach ($schedule as $index => $event) {
            if (! empty($event['stage'])) {
                $windows[$event['stage']] = [...$event, 'index' => $index];
            }
        }

        $errors = [];
        $previousEnd = $closesAt;
        $previousLabel = 'del cierre de inscripción';
        foreach (self::PHASE_LABELS as $phase => $label) {
            $event = $windows[$phase] ?? null;
            if ($event === null) {
                if ($requireAll) {
                    $errors['schedule.'.$phase] = 'Falta programar la ventana de '.$label.'.';
                }

                continue;
            }
            $path = 'schedule.'.$event['index'];
            if (empty($event['starts_at']) || empty($event['ends_at'])) {
                $errors[$path] = 'Indica el inicio y el término de '.$label.'.';

                continue;
            }
            $start = CarbonImmutable::parse($event['starts_at']);
            $end = CarbonImmutable::parse($event['ends_at']);
            if ($start->lte($previousEnd)) {
                $errors[$path.'.starts_at'] = $label.' debe iniciar después '.$previousLabel.'.';
            }
            if ($end->lte($start)) {
                $errors[$path.'.ends_at'] = 'El término de '.$label.' debe ser posterior a su inicio.';
            }
            if ($end->gt($previousEnd)) {
                $previousEnd = $end;
                $previousLabel = 'de que termine '.$label;
            }
        }

        return $errors;
    }

    public static function internalEvidenceAvailable(Application $application): bool
    {
        return isset($application->vacancy->stage_publications['external']) && self::externalPassed($application);
    }

    public static function evidence(Application $application): array
    {
        return $application->form_data['merits'] ?? [];
    }

    public static function curriculumIndex(Application $application): array
    {
        $criteria = self::criteria($application->vacancy);
        $order = array_flip(array_keys($criteria));

        return collect(self::evidence($application))
            ->sortBy(fn (array $entry): int => $order[$entry['criterion']] ?? PHP_INT_MAX)
            ->map(fn (array $entry): array => [
                'id' => $entry['id'],
                'rubric' => $criteria[$entry['criterion']]['rubric_name'] ?? 'Otros méritos',
                'criterion' => $criteria[$entry['criterion']]['name'] ?? $entry['criterion'],
                'description' => $entry['description'],
                'quantity' => $entry['quantity'],
                'document_key' => ($entry['reuse'] ?? null) ?: 'merito_'.$entry['id'],
            ])->values()->all();
    }

    public static function applicantView(Application $application): Application
    {
        if (! $application->submitted_at || ! self::configured($application->vacancy)) {
            return $application;
        }
        $publications = $application->vacancy->stage_publications ?? [];
        if (! isset($publications['aptitude'])) {
            $application->status = 'RECIBIDA';
            $application->makeHidden('review_notes');
            if ($application->relationLoaded('documents')) {
                $application->documents->makeHidden(['review_status', 'review_notes']);
            }
        } elseif ($application->status === 'EVALUADA' && ! $application->recruitmentCall->results_published_at
            && (! isset($publications['external']) || ($application->evaluation_outcome['stage'] ?? null) !== 'NO_SUPERA_EXTERNA')) {
            $application->status = 'APTO';
        }

        return $application;
    }

    public static function criteria(Vacancy $vacancy): array
    {
        $criteria = [];
        foreach ($vacancy->external_evaluation['rubrics'] ?? [] as $rubric) {
            foreach ($rubric['items'] as $item) {
                $criteria[$rubric['key'].':'.$item['key']] = [
                    ...$item,
                    'rubric' => $rubric['key'],
                    'rubric_name' => $rubric['name'],
                    'rubric_guidance' => $rubric['guidance'] ?? null,
                    'rubric_max' => $rubric['max'],
                ];
            }
        }

        return $criteria;
    }

    public static function meritsAfterProfileUpdate(Vacancy $vacancy, array $previous, array $data, array $documentKeys): array
    {
        $suggestions = array_intersect_key(self::academicMeritSuggestions($vacancy, $data), array_flip($documentKeys));
        $previousSuggestions = array_key_exists('merits', $previous) ? self::academicMeritSuggestions($vacancy, $previous) : [];
        $merits = [];
        $linked = [];
        foreach ($previous['merits'] ?? [] as $entry) {
            $key = $entry['reuse'] ?? null;
            if ($key && ! in_array($key, $documentKeys, true)) {
                continue;
            }
            if ($key && isset($suggestions[$key], $previousSuggestions[$key])
                && $entry['criterion'] === $previousSuggestions[$key]['criterion']
                && $entry['quantity'] === $previousSuggestions[$key]['quantity']
                && $entry['description'] === $previousSuggestions[$key]['description']) {
                $entry = [...$entry, ...$suggestions[$key]];
            }
            $merits[] = $entry;
            if ($key) {
                $linked[$key] = true;
            }
        }
        foreach (array_diff_key($suggestions, $previousSuggestions, $linked) as $entry) {
            if (count($merits) >= 150) {
                break;
            }
            $merits[] = ['id' => (string) Str::uuid(), ...$entry];
        }

        return $merits;
    }

    public static function academicMeritSuggestions(Vacancy $vacancy, array $formData): array
    {
        $criteria = self::criteria($vacancy);
        $mapping = [
            'doctor' => 'formacion:doctor',
            'maestro' => 'formacion:maestro',
            'bachiller' => 'formacion:bachiller',
            'titulo' => 'formacion:titulo',
            'segunda_especialidad' => 'formacion_servicio:especialidad',
        ];

        $merits = [];
        if (! ($vacancy->screening_rules['academic_credentials'] ?? false)) {
            $degree = $formData['degree'] ?? '';
            $entries = [
                'titulo' => ['titulo', $formData['professional_title'] ?? ''],
                'grado' => [$degree, ['maestro' => 'Maestría declarada', 'doctor' => 'Doctorado declarado'][$degree] ?? ''],
                'bachiller' => ['bachiller', ! empty($formData['bachelor_date']) ? 'Bachiller declarado · '.$formData['bachelor_date'] : ''],
            ];
            foreach ($entries as $key => [$kind, $description]) {
                if ($description !== '' && isset($mapping[$kind], $criteria[$mapping[$kind]])) {
                    $merits[$key] = ['criterion' => $mapping[$kind], 'quantity' => 1, 'description' => $description, 'reuse' => $key];
                }
            }

            return $merits;
        }

        foreach ($formData['credentials'] ?? [] as $credential) {
            $criterionKey = $mapping[$credential['kind'] ?? ''] ?? null;
            if (! $criterionKey || ! isset($criteria[$criterionKey]) || empty($credential['id'])) {
                continue;
            }
            $key = 'acad_'.$credential['id'];
            $merits[$key] = [
                'criterion' => $criterionKey,
                'quantity' => 1,
                'description' => trim(($credential['name'] ?? '').' · '.($credential['institution'] ?? ''), ' ·'),
                'reuse' => $key,
            ];
        }

        return $merits;
    }

    public static function scores(Application $application, ?array $validated = null): array
    {
        $vacancy = $application->vacancy;
        $criteria = self::criteria($vacancy);
        $entries = self::evidence($application);
        if ($validated !== null && count($validated) !== count($entries)) {
            throw ValidationException::withMessages(['merits' => 'Indica la cantidad acreditada de cada mérito. Usa cero para un sustento rechazado.']);
        }

        $scores = [];
        foreach ($vacancy->external_evaluation['rubrics'] as $rubric) {
            $scores[$rubric['key']] = 0;
        }
        $exclusive = [];
        $documents = $validated === null ? [] : $application->documents->keyBy('requirement_key')->all();
        foreach ($entries as $entry) {
            $criterion = $criteria[$entry['criterion']];
            $quantity = $validated === null ? $entry['quantity'] : ($validated[$entry['id']] ?? null);
            if (filter_var($quantity, FILTER_VALIDATE_INT) === false || $quantity < 0 || $quantity > $entry['quantity']) {
                throw ValidationException::withMessages(['merits' => 'La cantidad acreditada debe estar entre cero y la cantidad declarada.']);
            }
            if ($validated !== null && $quantity > 0 && ! isset($documents[($entry['reuse'] ?? null) ?: 'merito_'.$entry['id']])) {
                throw ValidationException::withMessages(['merits' => 'Solo puedes acreditar méritos que tengan un PDF adjunto.']);
            }
            $rubric = $criterion['rubric'];
            if (in_array($criterion['unit'], ['Grado más alto', 'Un solo título', 'Categoría más alta'], true)) {
                $unit = $criterion['unit'];
                $exclusive[$rubric][$unit] = max($exclusive[$rubric][$unit] ?? 0, $quantity > 0 ? $criterion['points'] : 0);
            } else {
                $scores[$rubric] += $quantity * $criterion['points'];
            }
        }
        foreach ($vacancy->external_evaluation['rubrics'] as $rubric) {
            $key = $rubric['key'];
            $scores[$key] = min($rubric['max'], round($scores[$key] + array_sum($exclusive[$key] ?? []), 2));
        }

        return $scores;
    }
}
