<?php

use App\Http\Controllers\ActaController;
use App\Http\Controllers\AppealController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\JuryRecusalController;
use App\Http\Controllers\ManagementController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\ProfileLookupController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\VacancyEvaluationController;
use App\Http\Controllers\VacancyManagementController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PortalController::class, 'index'])->name('portal');
Route::get('/convocatorias/{recruitmentCall}', [PortalController::class, 'call'])->name('calls.show');
Route::get('/plazas/{vacancy}', [PortalController::class, 'show'])->name('vacancies.show');
Route::get('/plazas/{vacancy}/documentos/{document}', [PortalController::class, 'vacancyDocument'])->whereUuid('document')->name('vacancies.documents.show');
Route::get('/resultados', [PortalController::class, 'results'])->name('results');
Route::get('/resultados/{recruitmentCall}/descargar', [PortalController::class, 'downloadResults'])->name('results.download');
Route::get('/ayuda', [PortalController::class, 'help'])->name('help');
Route::middleware('guest')->group(function () {
    Route::get('/ingresar', [AuthController::class, 'login'])->name('login');
    Route::post('/ingresar', [AuthController::class, 'authenticate'])->middleware('throttle:login');
    Route::get('/registro', [AuthController::class, 'register'])->name('register');
    Route::post('/registro', [AuthController::class, 'store'])->middleware('throttle:5,1');
    Route::post('/registro/consultar-dni', [AuthController::class, 'lookupRegistrationDni'])->middleware('throttle:registration-dni')->name('register.dni.lookup');
    Route::get('/recuperar-acceso', [AuthController::class, 'forgot'])->name('password.request');
    Route::post('/recuperar-acceso', [AuthController::class, 'sendReset'])->middleware('throttle:3,1')->name('password.email');
    Route::get('/restablecer/{token}', [AuthController::class, 'reset'])->name('password.reset');
    Route::post('/restablecer', [AuthController::class, 'updatePassword'])->middleware('throttle:5,1')->name('password.update');
});
Route::middleware('auth')->group(function () {
    Route::post('/salir', [AuthController::class, 'logout'])->name('logout');
    Route::get('/panel', [ManagementController::class, 'dashboard'])->name('dashboard');
    Route::get('/perfil', [ManagementController::class, 'profile'])->name('profile');
    Route::put('/perfil', [ManagementController::class, 'updateProfile'])->name('profile.update');
    Route::put('/perfil/formacion', [ManagementController::class, 'updateAcademicProfile'])->name('profile.academic.update');
    Route::get('/documentos/{document}', [ApplicationController::class, 'document'])->name('documents.show');
    Route::middleware('role:postulante')->group(function () {
        Route::post('/perfil/consultar-registro', ProfileLookupController::class)->middleware('throttle:profile-registry')->name('profile.registry.lookup');
        Route::get('/mis-postulaciones', [ApplicationController::class, 'index'])->name('applications.index');
        Route::post('/plazas/{vacancy}/postular', [ApplicationController::class, 'store'])->name('applications.store');
        Route::get('/mis-postulaciones/{application}', [ApplicationController::class, 'show'])->name('applications.show');
        Route::put('/mis-postulaciones/{application}/formulario', [ApplicationController::class, 'saveForm'])->name('applications.form');
        Route::put('/mis-postulaciones/{application}/meritos', [ApplicationController::class, 'saveMerits'])->name('applications.merits');
        Route::put('/mis-postulaciones/{application}', [ApplicationController::class, 'update'])->name('applications.update');
        Route::post('/mis-postulaciones/{application}/documentos', [ApplicationController::class, 'upload'])->middleware('throttle:30,1')->name('applications.upload');
        Route::post('/mis-postulaciones/{application}/enviar', [ApplicationController::class, 'submit'])->name('applications.submit');
        Route::get('/mis-postulaciones/{application}/cargo', [ApplicationController::class, 'receipt'])->name('applications.receipt');
        Route::get('/mis-postulaciones/{application}/curriculo', [ApplicationController::class, 'curriculum'])->name('applications.curriculum');
        Route::get('/mis-postulaciones/{application}/solicitud', [ApplicationController::class, 'registrationRequest'])->name('applications.registration-request');
        Route::delete('/mis-postulaciones/{application}', [ApplicationController::class, 'destroy'])->name('applications.destroy');
        Route::post('/mis-postulaciones/{application}/impugnaciones', [AppealController::class, 'store'])->name('appeals.store');
    });
    Route::middleware('role:administrador,gestor,jurado')->group(function () {
        Route::get('/expedientes', [ManagementController::class, 'applications'])->name('review.index');
        Route::get('/expedientes/{application}', [ReviewController::class, 'show'])->name('review.show');
        Route::post('/impugnaciones/{appeal}/resolver', [AppealController::class, 'resolve'])->name('appeals.resolve');
        Route::post('/actas/{acta}/firmar', [ActaController::class, 'sign'])->name('actas.sign');
    });
    Route::middleware('role:jurado')->group(function () {
        Route::post('/expedientes/{application}/aptitud', [ReviewController::class, 'eligibility'])->name('review.eligibility');
        Route::post('/expedientes/{application}/evaluacion', [ReviewController::class, 'evaluate'])->name('review.evaluate');
        Route::post('/plazas/{vacancy}/abstencion', [JuryRecusalController::class, 'store'])->name('jury.recusals.store');
    });
    Route::middleware('role:administrador,gestor')->prefix('gestion')->group(function () {
        Route::get('/convocatorias', [ManagementController::class, 'calls'])->name('management.calls');
        Route::get('/convocatorias/nueva', [VacancyManagementController::class, 'createFirst'])->name('management.calls.create');
        Route::post('/convocatorias/primera-plaza', [VacancyManagementController::class, 'storeFirst'])->name('management.calls.first-vacancy');
        Route::post('/convocatorias', [ManagementController::class, 'store'])->name('management.calls.store');
        Route::get('/convocatorias/{recruitmentCall}', [ManagementController::class, 'show'])->name('management.calls.show');
        Route::get('/convocatorias/{recruitmentCall}/editar', [ManagementController::class, 'edit'])->name('management.calls.edit');
        Route::put('/convocatorias/{recruitmentCall}', [ManagementController::class, 'update'])->name('management.calls.update');
        Route::get('/convocatorias/{recruitmentCall}/plazas/nueva', [VacancyManagementController::class, 'create'])->name('management.vacancies.create');
        Route::post('/convocatorias/{recruitmentCall}/plazas', [VacancyManagementController::class, 'store'])->name('management.vacancies.store');
        Route::get('/plazas/{vacancy}/editar', [VacancyManagementController::class, 'edit'])->name('management.vacancies.edit');
        Route::put('/plazas/{vacancy}', [VacancyManagementController::class, 'update'])->name('management.vacancies.update');
        Route::get('/plazas/{vacancy}/vista-previa', [VacancyManagementController::class, 'preview'])->name('management.vacancies.preview');
        Route::post('/plazas/{vacancy}/documentos', [VacancyManagementController::class, 'attach'])->name('management.vacancies.documents.store');
        Route::delete('/plazas/{vacancy}/documentos/{document}', [VacancyManagementController::class, 'detach'])->whereUuid('document')->name('management.vacancies.documents.destroy');
        Route::post('/convocatorias/{recruitmentCall}/cerrar-prueba', [ManagementController::class, 'closeDemo'])->name('management.demo.close');
        Route::post('/convocatorias/{recruitmentCall}/etapa', [ManagementController::class, 'transition'])->name('management.calls.transition');
        Route::put('/plazas/{vacancy}/formulario', [ManagementController::class, 'configureScreening'])->name('management.screening');
        Route::put('/plazas/{vacancy}/aptitud', [VacancyManagementController::class, 'aptitude'])->name('management.vacancies.aptitude');
        Route::put('/plazas/{vacancy}/cronograma', [VacancyManagementController::class, 'reschedule'])->name('management.vacancies.reschedule');
        Route::delete('/plazas/{vacancy}', [VacancyManagementController::class, 'destroy'])->name('management.vacancies.destroy');
        Route::delete('/convocatorias/{recruitmentCall}', [ManagementController::class, 'destroy'])->name('management.calls.destroy');
        Route::post('/limpiar-prueba', [ManagementController::class, 'cleanupDemo'])->name('management.demo.cleanup');
        Route::post('/plazas/{vacancy}/publicar-etapa', [VacancyManagementController::class, 'publishStage'])->name('management.vacancies.publish-stage');
        Route::get('/plazas/{vacancy}/aspectos-externos', [VacancyEvaluationController::class, 'edit'])->defaults('stage', 'external')->name('management.vacancies.external.edit');
        Route::put('/plazas/{vacancy}/aspectos-externos', [VacancyEvaluationController::class, 'update'])->defaults('stage', 'external')->name('management.vacancies.external.update');
        Route::get('/plazas/{vacancy}/aspectos-internos', [VacancyEvaluationController::class, 'edit'])->defaults('stage', 'internal')->name('management.vacancies.internal.edit');
        Route::put('/plazas/{vacancy}/aspectos-internos', [VacancyEvaluationController::class, 'update'])->defaults('stage', 'internal')->name('management.vacancies.internal.update');
        Route::put('/plazas/{vacancy}/jurados', [ManagementController::class, 'assign'])->name('management.jurors');
        Route::post('/abstenciones/{recusal}/resolver', [JuryRecusalController::class, 'resolve'])->name('jury.recusals.resolve');
        Route::get('/auditoria', [ManagementController::class, 'audit'])->name('audit');
    });
    Route::middleware('role:administrador')->prefix('gestion')->group(function () {
        Route::get('/usuarios', [ManagementController::class, 'users'])->name('users');
        Route::post('/usuarios', [ManagementController::class, 'createUser'])->name('users.store');
    });
});
