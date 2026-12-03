<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationDocument;
use App\Models\RecruitmentCall;
use App\Models\User;
use App\Models\Vacancy;
use App\Notifications\ApplicationReceived;
use App\Services\ApplicantScreening;
use App\Services\ExternalEvaluationRubric;
use App\Services\InternalEvaluationRubric;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StructuredApplicationTest extends TestCase
{
    private function rules(): array
    {
        return ['enabled' => true, 'minimum_degree' => 'maestro', 'minimum_experience_months' => 60, 'experience_type' => 'toda', 'count_from_bachelor' => true, 'minimum_training_hours' => 0, 'degree_points' => ['titulo' => 2, 'maestro' => 6, 'doctor' => 8], 'experience_points_per_year' => 1, 'experience_cap' => 10, 'training_hours_per_point' => 40, 'training_cap' => 5, 'fields' => []];
    }

    private function application(array $rules = []): Application
    {
        $this->travelTo('2026-11-02 12:00:00');
        $application = Application::factory()->create();
        $application->vacancy->update(['screening_rules' => array_replace($this->rules(), $rules)]);

        return $application->fresh();
    }

    private function payload(): array
    {
        return ['degree' => 'maestro', 'professional_title' => 'Licenciado en Educación', 'bachelor_date' => '2010-01-01', 'experience' => [['id' => (string) Str::uuid(), 'institution' => 'Institución de prueba', 'position' => 'Docente', 'type' => 'docente', 'start_date' => '2018-01-01', 'end_date' => '2023-12-31']], 'training' => [['id' => (string) Str::uuid(), 'name' => 'Curso de prueba', 'institution' => 'Centro de formación', 'date' => '2025-01-01', 'hours' => 80]], 'answers' => []];
    }

    public function test_dates_generate_a_server_calculated_score_and_ignore_an_injected_total(): void
    {
        $application = $this->application();
        $data = [...$this->payload(), 'declared_score' => 99999];
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $report = app(ApplicantScreening::class)->assess($application->fresh());
        $this->assertTrue($report['eligible']);
        $this->assertSame(2191, $report['experience_days']);
        $this->assertSame(6, $report['complete_years']);
        $this->assertSame('14.000', $application->fresh()->declared_score);
    }

    public function test_overlapping_and_adjacent_service_periods_do_not_duplicate_days(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $data['experience'][] = [...$data['experience'][0], 'id' => (string) Str::uuid(), 'start_date' => '2020-01-01', 'end_date' => '2022-12-31'];
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $report = app(ApplicantScreening::class)->assess($application->fresh());
        $this->assertSame(2191, $report['experience_days']);
        $this->assertSame('14.000', $application->fresh()->declared_score);
    }

    public function test_multiple_credentials_are_supported_and_only_the_best_verified_grade_and_one_title_score(): void
    {
        Notification::fake();
        Storage::fake('local');
        $application = $this->application(['academic_credentials' => true]);
        $data = [...$this->payload(), 'consent' => true];
        $data['credentials'] = array_map(
            fn (string $kind): array => ['id' => (string) Str::uuid(), 'kind' => $kind, 'name' => 'Credencial de prueba', 'institution' => 'Universidad de prueba', 'awarded_at' => '2012-01-01'],
            ['bachiller', 'bachiller', 'titulo', 'titulo', 'maestro', 'doctor'],
        );
        $path = '/mis-postulaciones/'.$application->id;
        $this->actingAs($application->user)->put($path.'/formulario', $data)->assertSessionHas('success');
        $application->refresh();
        $this->assertSame($data['credentials'], $application->form_data['credentials']);
        $this->assertArrayNotHasKey('degree', $application->form_data);
        $this->get($path)->assertInertia(fn (Assert $page) => $page->where('screening.academic_points', 10));
        $doctorKey = 'acad_'.$data['credentials'][5]['id'];
        $requirements = app(ApplicantScreening::class)->documents($application);
        foreach ($requirements as $requirement) {
            if ($requirement['required'] && $requirement['key'] !== $doctorKey) {
                ApplicationDocument::factory()->for($application)->create(['requirement_key' => $requirement['key']]);
            }
        }
        $this->post($path.'/enviar', ['confirm' => true])->assertSessionHasErrors('application');
        $file = new UploadedFile(database_path('fixtures/sustento-demo.pdf'), 'doctorado.pdf', 'application/pdf', null, true);
        $this->post($path.'/documentos', ['file' => $file, 'requirement_key' => $doctorKey])->assertSessionHas('success');
        $this->post($path.'/enviar', ['confirm' => true])->assertSessionHas('success');

        $juror = User::factory()->create(['role' => 'jurado']);
        $application->vacancy->jurors()->attach($juror);
        $application->recruitmentCall->update(['status' => 'EN_EVALUACION']);
        $verdicts = $application->documents()->get()->mapWithKeys(fn (ApplicationDocument $document): array => [
            $document->id => $document->requirement_key === $doctorKey ? 'NO_CUMPLE' : 'CUMPLE',
        ])->all();
        $reviewPath = '/expedientes/'.$application->id;
        $this->actingAs($juror)->post($reviewPath.'/aptitud', ['documents' => $verdicts, 'notes' => 'Revisión documental de prueba.'])->assertSessionHasErrors('academic_profile_confirmed');
        $this->post($reviewPath.'/aptitud', ['documents' => $verdicts, 'notes' => 'Revisión documental de prueba.', 'academic_profile_confirmed' => true])->assertSessionHas('success');
        $this->assertSame('APTO', $application->fresh()->status);
        $this->get($reviewPath)->assertInertia(fn (Assert $page) => $page->where('screening.academic_points', 10)->where('verifiedScreening.academic_points', 8));
    }

    public function test_editing_a_credential_requires_a_new_sustaining_document(): void
    {
        Storage::fake('local');
        $application = $this->application(['academic_credentials' => true, 'minimum_degree' => 'titulo', 'count_from_bachelor' => false]);
        $credential = ['id' => (string) Str::uuid(), 'kind' => 'titulo', 'name' => 'Título de prueba', 'institution' => 'Universidad de prueba', 'awarded_at' => '2012-01-01'];
        $data = [...$this->payload(), 'credentials' => [$credential]];
        $path = '/mis-postulaciones/'.$application->id;
        $this->actingAs($application->user)->put($path.'/formulario', $data)->assertSessionHas('success');
        $file = new UploadedFile(database_path('fixtures/sustento-demo.pdf'), 'titulo.pdf', 'application/pdf', null, true);
        $this->post($path.'/documentos', ['file' => $file, 'requirement_key' => 'acad_'.$credential['id']])->assertSessionHas('success');
        $document = $application->documents()->sole();

        $this->put($path.'/formulario', $data)->assertSessionHas('success');
        $this->assertModelExists($document);
        $data['credentials'][0]['institution'] = 'Otra universidad';
        $this->put($path.'/formulario', $data)->assertSessionHas('success');
        $this->assertModelMissing($document);
        Storage::disk('local')->assertMissing($document->path);
    }

    public function test_edited_profile_updates_linked_merits_and_only_asks_for_changed_support_again(): void
    {
        Storage::fake('local');
        $application = $this->application(['academic_credentials' => true, 'minimum_degree' => 'titulo', 'count_from_bachelor' => false]);
        $application->vacancy->update([
            'external_evaluation' => ExternalEvaluationRubric::template('NOMBRAMIENTO', 'AUXILIAR'),
            'internal_evaluation' => InternalEvaluationRubric::template('NOMBRAMIENTO', 'AUXILIAR'),
        ]);
        $title = ['id' => (string) Str::uuid(), 'kind' => 'titulo', 'name' => 'Título de prueba', 'institution' => 'Universidad de prueba', 'awarded_at' => '2012-01-01'];
        $degree = [...$title, 'id' => (string) Str::uuid(), 'kind' => 'maestro', 'name' => 'Maestría de prueba'];
        $data = [...$this->payload(), 'credentials' => [$title, $degree]];
        $titleKey = 'acad_'.$title['id'];
        $degreeKey = 'acad_'.$degree['id'];
        $experienceKey = 'exp_'.$data['experience'][0]['id'];
        $trainingKey = 'cap_'.$data['training'][0]['id'];
        $this->actingAs($application->user)->put(route('applications.form', $application), $data)->assertSessionHas('success');
        foreach ([$titleKey, $degreeKey, $experienceKey, $trainingKey] as $key) {
            $file = new UploadedFile(database_path('fixtures/sustento-demo.pdf'), 'sustento.pdf', 'application/pdf', null, true);
            $this->post(route('applications.upload', $application), ['file' => $file, 'requirement_key' => $key])->assertSessionHas('success');
        }
        $titleMerit = collect($application->fresh()->form_data['merits'])->firstWhere('reuse', $titleKey);

        $data['credentials'] = [[...$title, 'name' => 'Título corregido']];
        $data['experience'][0]['end_date'] = '2024-12-31';
        $this->put(route('applications.form', $application), $data)->assertSessionHas('success');

        $this->assertSame([$trainingKey], $application->documents()->pluck('requirement_key')->all());
        $response = $this->get(route('applications.show', $application));
        $response->assertInertia(fn (Assert $page) => $page
            ->where('application.form_data.merits', [[...$titleMerit, 'description' => 'Título corregido · Universidad de prueba']])
            ->where('curriculumIndex.0.document_key', $titleKey)
        );
        $requirements = collect($response->inertiaProps('documentRequirements'))->keyBy('key');
        $this->assertSame('Título corregido', $requirements[$titleKey]['label']);
        $this->assertSame('curriculo', $requirements[$titleKey]['section']);
        $this->assertStringContainsString('2024-12-31', $requirements[$experienceKey]['detail']);
        $this->assertFalse($requirements->has($degreeKey));
    }

    public function test_folder_b_adds_later_credentials_and_requires_distinct_relevant_supports(): void
    {
        $application = $this->application(['academic_credentials' => true]);
        $application->vacancy->update([
            'category' => 'PRINCIPAL',
            'requirements' => [['key' => 'solicitud', 'label' => 'Solicitud', 'required' => true]],
            'external_evaluation' => ExternalEvaluationRubric::template('NOMBRAMIENTO', 'PRINCIPAL'),
            'internal_evaluation' => InternalEvaluationRubric::template('NOMBRAMIENTO', 'PRINCIPAL'),
        ]);
        $title = ['id' => (string) Str::uuid(), 'kind' => 'titulo', 'name' => 'Título de prueba', 'institution' => 'Universidad de prueba', 'awarded_at' => '2012-01-01'];
        $doctorate = [...$title, 'id' => (string) Str::uuid(), 'kind' => 'doctor', 'name' => 'Doctorado de prueba'];
        $data = [...$this->payload(), 'credentials' => [$title]];
        $profileRoute = route('applications.form', $application);
        $meritsRoute = route('applications.merits', $application);
        $this->actingAs($application->user)->put($profileRoute, $data)->assertSessionHas('success');

        $data['credentials'][] = $doctorate;
        $this->put($profileRoute, $data)->assertSessionHas('success');
        $this->put($profileRoute, $data)->assertSessionHas('success');
        $response = $this->get(route('applications.show', $application));
        $response->assertInertia(fn (Assert $page) => $page
            ->has('curriculumIndex', 2)
            ->where('evaluationStatus.externalMinimum', 36)
            ->where('evaluationStatus.internalMinimum', 34)
            ->where('evaluationStatus.totalMinimum', 70));
        $merits = $application->fresh()->form_data['merits'];
        $this->assertSame(['acad_'.$title['id'], 'acad_'.$doctorate['id']], array_column($merits, 'reuse'));
        $this->assertSame('10.000', $application->fresh()->declared_score);

        $this->put($meritsRoute, ['merits' => [[...$merits[0], 'reuse' => 'solicitud']]])
            ->assertSessionHasErrors('merits.0.reuse');
        $this->put($meritsRoute, ['merits' => [...$merits, [...$merits[1], 'id' => (string) Str::uuid()]]])
            ->assertSessionHasErrors('merits.2.reuse');
        $this->assertSame($merits, $application->fresh()->form_data['merits']);
    }

    public function test_insufficient_experience_is_saved_but_blocks_documents_and_submission(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $data['experience'][0]['start_date'] = '2024-11-03';
        $data['experience'][0]['end_date'] = '2026-11-02';
        Storage::fake('local');
        Notification::fake();
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $this->get('/mis-postulaciones/'.$application->id)->assertInertia(fn (Assert $page) => $page->where('screening.eligible', false)->where('screening.experience_days', 730));
        $file = new UploadedFile(database_path('fixtures/sustento-demo.pdf'), 'titulo.pdf', 'application/pdf', null, true);
        $this->post('/mis-postulaciones/'.$application->id.'/documentos', ['file' => $file, 'requirement_key' => 'titulo'])->assertSessionHasErrors('application');
        $this->post('/mis-postulaciones/'.$application->id.'/enviar', ['confirm' => true])->assertSessionHasErrors('application');
        $this->assertSame('BORRADOR', $application->fresh()->status);
        Storage::disk('local')->assertEmpty();
        Notification::assertNothingSent();
    }

    #[DataProvider('professionalLicenseVerdicts')]
    public function test_folder_a_requires_the_license_pdf_for_submission_and_juror_review(string $verdict, string $status): void
    {
        Storage::fake('local');
        Notification::fake();
        $application = $this->application();
        $vacancy = $application->vacancy;
        $call = $application->recruitmentCall;
        $call->update(['status' => 'BORRADOR']);
        $this->actingAs(User::factory()->manager()->create());
        $editPage = $this->get(route('management.vacancies.edit', $vacancy));
        $editPage->assertInertia(fn (Assert $page) => $page
            ->has('folderAGuide', 12)
            ->where('folderAGuide.0.key', 'solicitud_inscripcion')
            ->where('folderAGuide.6.key', 'habilitacion')
            ->where('folderAGuide.9.required', false)
            ->where('folderAGuide.11.key', 'fotografia'));
        $guide = collect($editPage->inertiaProps('folderAGuide'));
        $this->put(route('management.vacancies.aptitude', $vacancy), [
            'screening_rules' => [...$this->rules(), 'professional_title_requirement' => 'Licenciado en Educación o afín', 'specialty_requirement' => 'Ciencias Naturales'],
            'requirements' => $guide->map(fn (array $item): array => [
                'key' => $item['key'],
                'label' => $item['label'],
                'required' => $item['key'] === 'habilitacion' || $item['required'],
            ])->all(),
        ])->assertSessionHas('success');
        $call->update(['status' => 'PUBLICADA']);

        $this->actingAs($application->user);
        $data = [...$this->payload(), 'consent' => true];
        $profileRoute = route('applications.form', $application);
        $uploadRoute = route('applications.upload', $application);
        $showRoute = route('applications.show', $application);
        $proof = fn (): UploadedFile => new UploadedFile(database_path('fixtures/sustento-demo.pdf'), 'constancia.pdf', 'application/pdf', null, true);
        $this->put($profileRoute, $data)->assertSessionHas('success');
        $this->get($showRoute)->assertInertia(fn (Assert $page) => $page->where('screening.eligible', false));
        $this->post($uploadRoute, ['file' => $proof(), 'requirement_key' => 'habilitacion'])->assertSessionHasErrors('application');

        $data['answers'] = ['especialidad' => 'Educación en Ciencias Naturales'];
        $this->put($profileRoute, $data)->assertSessionHas('success');
        $response = $this->get($showRoute);
        $response->assertInertia(fn (Assert $page) => $page
            ->where('screening.eligible', true)
            ->where('application.form_data.answers.especialidad', 'Educación en Ciencias Naturales')
        );
        $requirements = collect($response->inertiaProps('documentRequirements'))->keyBy('key');
        $this->assertSame($guide->pluck('key')->all(), $requirements->where('section', 'administrativos')->keys()->all());
        $this->assertSame('administrativos', $requirements['habilitacion']['section']);
        $this->assertTrue($requirements['habilitacion']['required']);
        $this->assertFalse($requirements->has(ApplicantScreening::LICENSE_DOCUMENT_KEY));
        $this->post($uploadRoute, ['file' => $proof(), 'requirement_key' => 'solicitud_inscripcion'])->assertSessionHas('success');
        foreach ($requirements->where('required', true)->keys()->diff(['solicitud_inscripcion', 'habilitacion', 'dj_nepotismo']) as $key) {
            ApplicationDocument::factory()->for($application)->create(['requirement_key' => $key]);
        }
        $this->post(route('applications.submit', $application), ['confirm' => true])->assertSessionHasErrors('application');
        $this->post($uploadRoute, ['file' => $proof(), 'requirement_key' => 'dj_nepotismo'])->assertSessionHas('success');
        $this->post(route('applications.submit', $application), ['confirm' => true])->assertSessionHasErrors('application');
        $this->post($uploadRoute, ['file' => $proof(), 'requirement_key' => 'habilitacion'])->assertSessionHas('success');
        $this->post(route('applications.submit', $application), ['confirm' => true])->assertSessionHas('success');
        $this->assertSame('RECIBIDA', $application->fresh()->status);
        $this->get(route('applications.receipt', $application))->assertOk()->assertSeeInOrder(['Fólder A', 'Constancia de habilitación']);

        $juror = User::factory()->create(['role' => 'jurado']);
        $vacancy->jurors()->attach($juror);
        $call->update(['status' => 'EN_EVALUACION']);
        $this->actingAs($juror)->get(route('review.show', $application))->assertInertia(fn (Assert $page) => $page
            ->where('documentRequirements.6.key', 'habilitacion')
            ->where('documentRequirements.6.section', 'administrativos'));
        $documents = $application->documents()->pluck('requirement_key', 'id')->map(fn (string $key): string => $key === 'habilitacion' ? $verdict : 'CUMPLE')->all();
        $licenseId = $application->documents()->where('requirement_key', 'habilitacion')->sole()->id;
        $review = ['notes' => 'Se revisó el expediente y el documento de habilitación.', 'academic_profile_confirmed' => true, 'documents' => $documents];
        unset($review['documents'][$licenseId]);
        $this->post(route('review.eligibility', $application), $review)->assertSessionHasErrors('documents');
        $this->post(route('review.eligibility', $application), [...$review, 'documents' => $documents])->assertSessionHas('success');
        $this->assertSame($status, $application->fresh()->status);
    }

    public static function professionalLicenseVerdicts(): array
    {
        return ['vigente' => ['CUMPLE', 'APTO'], 'rechazada' => ['NO_CUMPLE', 'NO_APTO']];
    }

    public function test_editing_a_legacy_profile_preserves_its_uploaded_license_in_folder_a(): void
    {
        Storage::fake('local');
        $application = $this->application(['require_professional_license' => true]);
        $data = $this->payload();
        $application->update(['form_data' => [...$data, 'answers' => ['colegiatura' => 'Sí, habilitado']]]);
        $license = ApplicationDocument::factory()->for($application)->create(['requirement_key' => ApplicantScreening::LICENSE_DOCUMENT_KEY]);
        Storage::disk('local')->put($license->path, 'constancia ya cargada');

        $this->actingAs($application->user)->put(route('applications.form', $application), $data)->assertSessionHas('success');

        $response = $this->get(route('applications.show', $application));
        $response->assertInertia(fn (Assert $page) => $page
            ->where('screening.eligible', true)
            ->missing('application.form_data.answers.colegiatura'));
        $requirements = collect($response->inertiaProps('documentRequirements'))->keyBy('key');
        $this->assertSame('administrativos', $requirements[ApplicantScreening::LICENSE_DOCUMENT_KEY]['section']);
        $this->assertModelExists($license);
        Storage::disk('local')->assertExists($license->path);
    }

    public function test_experience_before_bachelor_and_an_unaccepted_experience_type_are_excluded(): void
    {
        $application = $this->application(['experience_type' => 'profesional']);
        $data = $this->payload();
        $data['bachelor_date'] = '2022-01-01';
        $data['experience'][0]['type'] = 'profesional';
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $report = app(ApplicantScreening::class)->assess($application->fresh());
        $this->assertSame(730, $report['experience_days']);
        $this->assertFalse($report['eligible']);
        $data['experience'][0]['type'] = 'docente';
        $this->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $this->assertSame(0, app(ApplicantScreening::class)->assess($application->fresh())['experience_days']);
    }

    public function test_future_dates_and_reversed_dates_are_rejected_without_persisting(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $data['experience'][0]['end_date'] = '2030-01-01';
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHasErrors('experience.0.end_date');
        $this->assertNull($application->fresh()->form_data);
        $data['experience'][0]['end_date'] = '2017-01-01';
        $this->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHasErrors(['experience.0.end_date' => 'La fecha de fin no puede ser anterior al inicio del servicio.']);
    }

    public function test_custom_required_selection_blocks_progress_until_its_expected_value_is_given(): void
    {
        $field = ['key' => 'idioma', 'label' => 'Idioma requerido de prueba', 'type' => 'select', 'required' => true, 'options' => ['Básico', 'Intermedio'], 'expected_value' => 'Intermedio', 'requires_document' => true];
        $application = $this->application(['fields' => [$field]]);
        $data = $this->payload();
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $this->assertFalse(app(ApplicantScreening::class)->assess($application->fresh())['eligible']);
        $data['answers'] = ['idioma' => 'Intermedio'];
        $this->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $this->assertTrue(app(ApplicantScreening::class)->assess($application->fresh())['eligible']);
        $this->assertContains('campo_idioma', array_column(app(ApplicantScreening::class)->documents($application->fresh()), 'key'));
    }

    public function test_doctor_degree_and_caps_are_applied_without_accumulating_other_degrees(): void
    {
        $application = $this->application(['experience_cap' => 3, 'training_cap' => 1]);
        $data = $this->payload();
        $data['degree'] = 'doctor';
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $report = app(ApplicantScreening::class)->assess($application->fresh());
        $this->assertSame(8.0, $report['academic_points']);
        $this->assertSame(3.0, $report['experience_points']);
        $this->assertSame(1.0, $report['training_points']);
        $this->assertSame('12.000', $application->fresh()->declared_score);
    }

    public function test_each_claimed_service_period_and_course_requires_evidence_at_submission(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $application->update(['form_data' => $data, 'consented_at' => now()]);
        ApplicationDocument::factory()->for($application)->create();
        ApplicationDocument::factory()->for($application)->create(['requirement_key' => 'grado']);
        ApplicationDocument::factory()->for($application)->create(['requirement_key' => 'bachiller']);
        Notification::fake();
        $this->actingAs($application->user)->post('/mis-postulaciones/'.$application->id.'/enviar', ['confirm' => true])->assertSessionHasErrors('application');
        $this->assertSame('BORRADOR', $application->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_submitted_form_and_screening_snapshot_remain_frozen(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $application->update(['form_data' => $data, 'consented_at' => now()]);
        foreach (app(ApplicantScreening::class)->documents($application) as $required) {
            ApplicationDocument::factory()->for($application)->create(['requirement_key' => $required['key']]);
        }Notification::fake();
        $this->actingAs($application->user)->post('/mis-postulaciones/'.$application->id.'/enviar', ['confirm' => true])->assertSessionHas('success');
        Notification::assertSentTo($application->user, ApplicationReceived::class);
        $snapshot = $application->fresh()->screening_snapshot;
        $this->assertTrue($snapshot['eligible']);
        $this->assertSame('14.000', $application->fresh()->declared_score);
        $this->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertConflict();
        $this->travelTo('2027-01-01');
        $this->assertSame($snapshot, app(ApplicantScreening::class)->assess($application->fresh()));
    }

    public function test_admin_configures_the_form_only_while_the_call_is_a_draft(): void
    {
        $application = $this->application();
        $application->recruitmentCall->update(['status' => 'BORRADOR']);
        $manager = User::factory()->manager()->create();
        $rules = $this->rules();
        $rules['minimum_experience_months'] = 24;
        $rules['academic_credentials'] = true;
        $rules['allow_residency'] = false;
        $rules['degree_points']['bachiller'] = 1;
        $this->actingAs($manager)->put('/gestion/plazas/'.$application->vacancy_id.'/formulario', ['screening_rules' => $rules])->assertSessionHas('success');
        $this->assertSame(24, $application->vacancy->fresh()->screening_rules['minimum_experience_months']);
        $this->assertTrue($application->vacancy->fresh()->screening_rules['academic_credentials']);
        $application->recruitmentCall->update(['status' => 'PUBLICADA']);
        $this->put('/gestion/plazas/'.$application->vacancy_id.'/formulario', ['screening_rules' => $this->rules()])->assertConflict();
    }

    public function test_another_applicant_cannot_update_the_structured_answers(): void
    {
        $application = $this->application();
        $other = User::factory()->create();
        $this->actingAs($other)->put('/mis-postulaciones/'.$application->id.'/formulario', $this->payload())->assertNotFound();
        $this->assertNull($application->fresh()->form_data);
    }

    public function test_demo_credentials_use_the_dni_and_install_without_fake_applications(): void
    {
        $this->travelTo('2026-11-02');
        $this->app['env'] = 'local';
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['recruitment.demo' => true]);
        $this->artisan('unheval:demo')->assertSuccessful();
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('vacancies', 2);
        foreach (['admin' => '90000001', 'gestor' => '90000002', 'jurado' => '90000003', 'jurado2' => '90000004', 'jurado3' => '90000005', 'postulante' => '90000006'] as $account => $dni) {
            $this->post('/ingresar', ['email' => $account.'@demo.test', 'password' => $dni])->assertRedirect(route('dashboard'));
            $this->assertAuthenticated();
            $this->post('/salir')->assertRedirect(route('portal'));
        }
    }

    public function test_demo_stage_shortcut_is_not_available_for_an_official_call(): void
    {
        $this->travelTo('2026-11-02');
        $this->app['env'] = 'local';
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['recruitment.demo' => true]);
        $call = RecruitmentCall::factory()->create(['is_demo' => false]);
        $this->actingAs(User::factory()->manager()->create())->post('/gestion/convocatorias/'.$call->id.'/cerrar-prueba')->assertNotFound();
        $this->assertSame('PUBLICADA', $call->fresh()->status);
    }

    public function test_demo_can_close_registration_without_changing_the_server_clock(): void
    {
        $this->travelTo('2026-11-02 12:00:00');
        $this->app['env'] = 'local';
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['recruitment.demo' => true]);
        $call = RecruitmentCall::factory()->create();
        $this->actingAs(User::factory()->manager()->create())->post('/gestion/convocatorias/'.$call->id.'/cerrar-prueba')->assertSessionHas('success');
        $this->assertSame('EN_EVALUACION', $call->fresh()->status);
        $this->assertSame('2026-11-02 11:59:59', $call->fresh()->closes_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-02 12:00:00', now()->format('Y-m-d H:i:s'));
    }

    public function test_demo_can_start_evaluation_without_extending_an_expired_deadline(): void
    {
        $this->travelTo('2026-11-02 12:00:00');
        $this->app['env'] = 'local';
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['recruitment.demo' => true]);
        $call = RecruitmentCall::factory()->create(['closes_at' => '2026-11-02 10:30:00']);

        $this->actingAs(User::factory()->manager()->create())
            ->post(route('management.demo.close', $call))->assertSessionHas('success');

        $call->refresh();
        $this->assertSame('EN_EVALUACION', $call->status);
        $this->assertSame('2026-11-02 10:30:00', $call->closes_at->format('Y-m-d H:i:s'));
    }

    public function test_demo_cannot_close_registration_at_its_opening_instant(): void
    {
        $this->travelTo('2026-11-02 12:00:00');
        $this->app['env'] = 'local';
        $this->withoutMiddleware(PreventRequestForgery::class);
        config(['recruitment.demo' => true]);
        $call = RecruitmentCall::factory()->create(['opens_at' => now()]);

        $this->actingAs(User::factory()->manager()->create())
            ->post(route('management.demo.close', $call))->assertSessionHasErrors([
                'status' => 'Espera a que comience la inscripción antes de cerrar la prueba.',
            ]);

        $this->assertSame('PUBLICADA', $call->fresh()->status);
    }

    public function test_upcoming_call_is_visible_with_documents_but_cannot_receive_applications(): void
    {
        $this->travelTo('2026-11-02');
        $call = RecruitmentCall::factory()->create(['opens_at' => now()->addDay(), 'closes_at' => now()->addDays(2)]);
        $vacancy = Vacancy::factory()->for($call)->create();
        $this->get('/')->assertInertia(fn (Assert $page) => $page->has('vacancies.data', 1)->where('vacancies.data.0.id', $vacancy->id));
        $this->get('/convocatorias/'.$call->id)->assertOk();
        $this->actingAs(User::factory()->create())->post('/plazas/'.$vacancy->id.'/postular')->assertSessionHasErrors('application');
        $this->assertDatabaseCount('applications', 0);
    }

    public static function calendarBoundaries(): array
    {
        return ['five complete years' => ['2021-11-03', 1826, true], 'one day short' => ['2021-11-04', 1825, false]];
    }

    #[DataProvider('calendarBoundaries')]
    public function test_calendar_minimum_includes_ongoing_service_and_distinguishes_one_day(string $start, int $days, bool $eligible): void
    {
        $application = $this->application();
        $data = $this->payload();
        $data['experience'][0]['start_date'] = $start;
        $data['experience'][0]['end_date'] = null;
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $report = app(ApplicantScreening::class)->assess($application->fresh());
        $this->assertSame($days, $report['experience_days']);
        $this->assertSame($eligible, $report['eligible']);
    }

    public function test_adjacent_periods_in_reverse_order_count_as_one_continuous_service(): void
    {
        $application = $this->application();
        $data = $this->payload();
        $data['experience'][0]['start_date'] = '2021-01-01';
        $data['experience'][] = [...$data['experience'][0], 'id' => (string) Str::uuid(), 'start_date' => '2018-01-01', 'end_date' => '2020-12-31'];
        $this->actingAs($application->user)->put('/mis-postulaciones/'.$application->id.'/formulario', $data)->assertSessionHas('success');
        $this->assertSame(2191, app(ApplicantScreening::class)->assess($application->fresh())['experience_days']);
    }

    public function test_manager_cannot_configure_an_impossible_selection_answer(): void
    {
        $application = $this->application();
        $application->recruitmentCall->update(['status' => 'BORRADOR']);
        $rules = $this->rules();
        $rules['fields'] = [['key' => 'nivel', 'label' => 'Nivel requerido', 'type' => 'select', 'required' => true, 'requires_document' => true, 'options' => ['Básico', 'Intermedio'], 'expected_value' => 'Avanzado']];
        $this->actingAs(User::factory()->manager()->create())->put('/gestion/plazas/'.$application->vacancy_id.'/formulario', ['screening_rules' => $rules])->assertSessionHasErrors(['screening_rules.fields.0.expected_value' => 'La respuesta exigida debe pertenecer a las opciones disponibles.']);
        $this->assertSame([], $application->vacancy->fresh()->screening_rules['fields']);
    }
}
