@extends('application-print')
@section('title', 'Solicitud de inscripción al concurso público docente')
@section('document-class', 'registration-letter')

@section('document-styles')
    @page { size: A4; margin: 22mm 25mm; }
    .registration-letter {
        box-sizing: border-box;
        color: #20272e;
        max-width: 800px;
        padding: clamp(24px, 6vw, 64px);
        font: 16px/1.55 Georgia, "Times New Roman", serif;
        overflow-wrap: break-word;
    }
    .letter-header { border-bottom: 1px solid #a6b6c3; padding-bottom: 16px; }
    .letter-header img { display: block; width: 185px; max-width: 100%; height: auto; }
    .letter-header h1 { color: #163b57; font-size: 24px; line-height: 1.2; margin: 12px 0 0; }
    .registration-letter .demo-notice {
        color: #80511a;
        font: 12px/1.4 Arial, sans-serif;
        margin: 12px 0;
    }
    .letter-date { text-align: right; margin: 26px 0 28px; }
    .letter-recipient { margin: 0 0 22px; }
    .letter-body p { margin: 0 0 15px; }
    .letter-signature { break-inside: avoid; width: min(100%, 330px); margin: 55px auto 12px; text-align: center; }
    .letter-signature .name { border-top: 1px solid #25333e; padding-top: 8px; }
    .letter-contact { font-size: 13px; line-height: 1.5; margin-top: 12px; overflow-wrap: anywhere; }
    @media screen {
        html:has(.registration-letter) { background: #f0f3f5; }
        .registration-letter { background: #fff; border: 1px solid #d7e0e7; margin: 24px auto; }
    }
    @media print {
        .registration-letter { margin: 0; padding: 0; max-width: none; font-size: 11.5pt; }
        .letter-header h1 { font-size: 18pt; }
    }
@endsection

@section('document-header')
    <header class="letter-header">
        <img src="{{ asset('images/unheval.png') }}" alt="Universidad Nacional Hermilio Valdizán">
        <h1>@yield('title')</h1>
    </header>
@endsection

@section('content')
    <p class="letter-date">
        Huánuco, {{ ($application->submitted_at ?? now())->locale('es')->translatedFormat('j \\d\\e F \\d\\e Y') }}
    </p>
    <p class="letter-recipient">
        <strong>Señor(a) Decano(a) de la Facultad de {{ $application->vacancy->faculty }}</strong><br>
        Universidad Nacional Hermilio Valdizán<br>
        Presente.
    </p>

    <main class="letter-body">
        <p>De mi consideración:</p>
        <p>
            Yo, <strong>{{ $applicant['name'] }}</strong>, con DNI N.º {{ $applicant['document_number'] }},
            solicito mi inscripción en la convocatoria <strong>«{{ $application->recruitmentCall->title }}»</strong>
            para postular a la plaza de la Escuela Profesional de {{ $application->vacancy->school }}.
        </p>
        <p>
            La plaza corresponde a la modalidad de
            {{ $application->recruitmentCall->modality === 'CONTRATO' ? 'contratación' : 'nombramiento' }},
            categoría {{ $application->vacancy->category }}, con una dedicación de
            {{ $application->vacancy->weekly_hours }} horas semanales.
            Su código de registro AIRHSP es <strong>{{ $application->vacancy->airhsp }}</strong>@if ($application->vacancy->cap)
                y su número CAP es {{ $application->vacancy->cap }}@endif.
        </p>
        <p>Presento mi expediente para su revisión conforme a las bases y solicito que se tramite mi inscripción.</p>
        <p>Atentamente,</p>
    </main>

    <div class="letter-signature">
        <div class="name"><strong>{{ $applicant['name'] }}</strong></div>
        <div>Firma del postulante · DNI N.º {{ $applicant['document_number'] }}</div>
        <div class="letter-contact">
            Correo: {{ $applicant['email'] }}<br>
            Teléfono: {{ $applicant['phone'] }}
        </div>
    </div>
@endsection
