<?php

return [
    'demo' => (bool) env('RECRUITMENT_DEMO', false),
    // Habilita la publicación y calificación de convocatorias oficiales
    // (no de demostración). Requiere validar la normativa con la universidad.
    'allow_official' => (bool) env('RECRUITMENT_ALLOW_OFFICIAL', false),
    'max_file_kb' => 5120,
    'appointment_folder_a' => [
        ['key' => 'solicitud_inscripcion', 'label' => 'Solicitud de inscripción dirigida al decano', 'required' => true, 'detail' => 'Indica la plaza o carga lectiva, la facultad y la escuela profesional.'],
        ['key' => 'dj_incompatibilidad', 'label' => 'Declaración jurada sobre incompatibilidad horaria, remunerativa o de cargos', 'required' => true, 'detail' => 'Incluye el compromiso escrito de renunciar a la situación incompatible si ganas la plaza.'],
        ['key' => 'dj_reglamento_perfil', 'label' => 'Declaración jurada de conocimiento del reglamento y cumplimiento del perfil', 'required' => true, 'detail' => 'Declara que conoces y aceptas el reglamento y que reúnes los requisitos y el perfil de la plaza.'],
        ['key' => 'dj_nepotismo', 'label' => 'Declaración jurada sobre incompatibilidad por parentesco', 'required' => true, 'detail' => 'Declara que no incurres en incompatibilidad por parentesco según las bases.'],
        ['key' => 'dj_inhabilitados', 'label' => 'Declaración jurada sobre el Registro de Inhabilitados', 'required' => true, 'detail' => 'Declara que no estás inscrito en el registro indicado en las bases.'],
        ['key' => 'dj_impedimentos', 'label' => 'Declaración jurada sobre otros impedimentos para trabajar en una institución pública', 'required' => true, 'detail' => 'Declara que no incurres en las demás causales de impedimento indicadas en las bases.'],
        ['key' => 'habilitacion', 'label' => 'Constancia de habilitación profesional vigente', 'required' => false, 'detail' => 'Adjunta la constancia de tu colegio profesional cuando corresponda a la plaza.'],
        ['key' => 'dj_delitos', 'label' => 'Declaración jurada sobre los delitos contemplados en la Ley N.º 29988', 'required' => true, 'detail' => 'Usa el formato de las bases para declarar lo relativo a los delitos y restricciones contemplados en la guía.'],
        ['key' => 'dj_separacion', 'label' => 'Declaración jurada sobre separación temporal o definitiva', 'required' => true, 'detail' => 'Declara que no estás separado por hostigamiento sexual, terrorismo o violación sexual.'],
        ['key' => 'bonificacion_discapacidad', 'label' => 'Sustento de discapacidad para bonificación final', 'required' => false, 'detail' => 'Si solicitas la bonificación, adjunta la resolución de inscripción del CONADIS o el certificado de discapacidad indicado en la guía.'],
        ['key' => 'identidad', 'label' => 'Copia del DNI', 'required' => true, 'detail' => 'Adjunta una copia legible en PDF.'],
        ['key' => 'fotografia', 'label' => 'Fotografía actual tamaño pasaporte', 'required' => true, 'detail' => 'Presenta la fotografía con fondo blanco en un PDF.'],
    ],
];
