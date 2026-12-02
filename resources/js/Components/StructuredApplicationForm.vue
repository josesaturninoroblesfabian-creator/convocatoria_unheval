<script setup>
import { computed, watch } from "vue";
import { useForm } from "@inertiajs/vue3";
import AcademicCredentialFields from "./AcademicCredentialFields.vue";
import Errors from "./Errors.vue";
import Icon from "./Icon.vue";
import ScreeningSummary from "./ScreeningSummary.vue";
import { url } from "../lib/ui";
import {
    academicCredentialLabels,
    academicCredentialLimit,
    screeningRecordId,
} from "../lib/screening";
const props = defineProps({
    application: Object,
    report: Object,
    editable: Boolean,
    profileEvidencePending: Boolean,
    canUploadProfileEvidence: Boolean,
    profileCredentials: { type: Array, default: () => [] },
});
const emit = defineEmits(["continue", "dirty"]);
const initial = props.application.form_data || {};
const usesCredentials = computed(
    () => !!props.report?.rules?.academic_credentials,
);
const licenseRequired = computed(() =>
    Boolean(props.report.rules.require_professional_license),
);
const specificFields = computed(() =>
    (props.report.rules.fields ?? []).filter(
        (field) =>
            !(licenseRequired.value && field.key === "colegiatura") &&
            !(
                props.report.rules.specialty_requirement &&
                field.key === "especialidad"
            ),
    ),
);
const form = useForm({
    ...(usesCredentials.value
        ? { credentials: initial.credentials || [] }
        : {
              degree: initial.degree || "",
              professional_title: initial.professional_title || "",
              bachelor_date: initial.bachelor_date || "",
          }),
    experience: initial.experience || [],
    training: initial.training || [],
    answers: initial.answers || {},
});
const showExperience = computed(
    () =>
        Number(props.report.rules.minimum_experience_months) > 0 ||
        form.experience.length > 0,
);
const showTraining = computed(
    () =>
        Number(props.report.rules.minimum_training_hours) > 0 ||
        form.training.length > 0,
);
watch(
    () => form.isDirty,
    (dirty) => emit("dirty", dirty),
);
function credentialKey(credential) {
    return JSON.stringify(
        [
            credential.kind,
            credential.name,
            credential.institution,
            credential.awarded_at,
        ].map((value) => value.trim().toLowerCase()),
    );
}
const availableCredentials = computed(() => {
    const existing = new Set((form.credentials ?? []).map(credentialKey));
    return props.profileCredentials.filter(
        (credential) =>
            credential.awarded_at <= props.report.cutoff &&
            (credential.kind !== "segunda_especialidad" ||
                props.report.rules.allow_residency) &&
            !existing.has(credentialKey(credential)),
    );
});
function copyCredential(credential) {
    form.credentials.push({ ...credential, id: screeningRecordId() });
}
function experience() {
    form.experience.push({
        id: screeningRecordId(),
        institution: "",
        position: "",
        type:
            props.report.rules.experience_type === "docente"
                ? "docente"
                : "profesional",
        start_date: "",
        end_date: "",
    });
}
function training() {
    form.training.push({
        id: screeningRecordId(),
        name: "",
        institution: "",
        date: "",
        hours: 0,
    });
}
function save(advance = false) {
    form.put(url(`/mis-postulaciones/${props.application.id}/formulario`), {
        preserveScroll: true,
        onSuccess: (page) => {
            form.defaults();
            emit("dirty", false);
            if (advance && page.props.screening?.eligible) emit("continue");
        },
    });
}
function example(years, topDegree = "maestro") {
    const end = props.report.cutoff;
    const start = new Date(end + "T12:00:00Z");
    start.setUTCFullYear(start.getUTCFullYear() - years);
    const professionalTitle =
        props.application.vacancy.airhsp === "000206"
            ? "Licenciado en Turismo y Hotelería"
            : "Licenciado en Educación, especialidad Biología y Química";
    if (usesCredentials.value) {
        form.credentials = [
            {
                kind: "bachiller",
                name: "Bachiller de ejemplo",
                awarded_at: "2015-01-01",
            },
            {
                kind: "titulo",
                name: professionalTitle,
                awarded_at: "2016-01-01",
            },
            {
                kind: topDegree,
                name:
                    topDegree === "doctor"
                        ? "Doctorado de ejemplo"
                        : "Maestría de ejemplo",
                awarded_at: "2020-01-01",
            },
        ].map((credential) => ({
            ...credential,
            id: screeningRecordId(),
            institution: "Universidad de ejemplo",
        }));
    } else {
        form.degree = topDegree;
        form.professional_title = professionalTitle;
        form.bachelor_date = "2015-01-01";
    }
    form.experience = [
        {
            id: screeningRecordId(),
            institution: "Institución de ejemplo",
            position: "Docente de prueba",
            type: "docente",
            start_date: start.toISOString().slice(0, 10),
            end_date: end,
        },
    ];
    form.training = [
        {
            id: screeningRecordId(),
            name: "Capacitación de ejemplo",
            institution: "Centro de formación de prueba",
            date: end,
            hours: 80,
        },
    ];
    for (const f of specificFields.value) {
        form.answers[f.key] =
            f.expected_value || f.options?.[0] || "Cumple requisito";
    }
    if (props.report.rules.specialty_requirement) {
        form.answers.especialidad = "Especialidad de ejemplo";
    }
    if (licenseRequired.value) {
        form.answers.colegiatura = "Sí, habilitado";
    }
}
</script>
<template>
    <section v-if="report?.enabled" class="structured-form">
        <div class="panel-heading">
            <Icon name="ClipboardCheck" />
            <h2>Requisitos mínimos de la plaza</h2>
        </div>
        <p class="muted">
            Declara los datos que acreditan el perfil de la plaza. Al guardar,
            verás qué mínimos cumples. Los PDF de formación y experiencia se
            adjuntan en el Fólder B.
        </p>
        <div v-if="$page.props.demo && editable" class="demo-notice row wrap">
            <span>Casos ficticios para la demostración:</span
            ><button
                type="button"
                class="btn btn-outline btn-sm"
                @click="example(2)"
            >
                Ejemplo de 2 años</button
            ><button
                type="button"
                class="btn btn-outline btn-sm"
                @click="example(6)"
            >
                Ejemplo de 6 años</button
            ><button
                type="button"
                class="btn btn-outline btn-sm"
                @click="example(6, 'doctor')"
            >
                Ejemplo con doctorado
            </button>
        </div>
        <Errors :errors="form.errors" />
        <form @submit.prevent="save($event.submitter?.value === 'documents')">
            <fieldset :disabled="!editable || form.processing">
                <div class="notice">
                    <p>
                        <strong>Título profesional solicitado</strong> ·
                        {{
                            report.rules.professional_title_requirement ||
                            "Según el perfil de la plaza"
                        }}
                    </p>
                    <p>
                        <strong>Grado académico mínimo</strong> ·
                        {{
                            academicCredentialLabels[
                                report.rules.minimum_degree
                            ]
                        }}
                    </p>
                </div>
                <template v-if="usesCredentials">
                    <h3>Formación profesional</h3>
                    <p class="footnote">
                        Registra el título y el grado con los que acreditas el
                        perfil. Si la plaza cuenta la experiencia desde el
                        bachiller, registra también ese grado y su fecha.
                    </p>
                    <details
                        v-if="profileCredentials.length"
                        class="entry-card"
                    >
                        <summary>Copiar credenciales de mi perfil</summary>
                        <p class="muted">
                            Elige las credenciales que quieras declarar en esta
                            plaza. Después deberás adjuntar sus sustentos.
                        </p>
                        <p v-if="!availableCredentials.length" class="muted">
                            No hay credenciales adicionales disponibles para
                            copiar.
                        </p>
                        <div
                            v-for="credential in availableCredentials"
                            :key="credential.id"
                            class="row between wrap"
                        >
                            <div>
                                <b>{{ credential.name }}</b>
                                <p class="muted">
                                    {{
                                        academicCredentialLabels[
                                            credential.kind
                                        ]
                                    }}
                                    · {{ credential.institution }}
                                </p>
                            </div>
                            <button
                                type="button"
                                class="btn btn-outline btn-sm"
                                :disabled="
                                    form.credentials.length >=
                                    academicCredentialLimit
                                "
                                :aria-label="'Copiar ' + credential.name"
                                @click="copyCredential(credential)"
                            >
                                Copiar
                            </button>
                        </div>
                    </details>
                    <AcademicCredentialFields
                        v-model="form.credentials"
                        :date-limit="report.cutoff"
                        :allow-residency="Boolean(report.rules.allow_residency)"
                        screening
                    />
                </template>
                <div v-else class="form-grid">
                    <label
                        >Título profesional que posees<input
                            v-model="form.professional_title"
                            maxlength="250"
                            placeholder="Denominación de tu título profesional" /></label
                    ><label
                        >Mayor grado académico<select v-model="form.degree">
                            <option value="">Seleccionar</option>
                            <option value="titulo">Título profesional</option>
                            <option value="maestro">Maestro / Magíster</option>
                            <option value="doctor">Doctor</option>
                        </select></label
                    ><label
                        >Fecha de obtención del bachiller<input
                            v-model="form.bachelor_date"
                            type="date"
                            :max="report.cutoff"
                    /></label>
                </div>
                <label v-if="report.rules.specialty_requirement">
                    Especialidad que acreditas
                    <small
                        >Solicitada ·
                        {{ report.rules.specialty_requirement }}</small
                    >
                    <input
                        v-model="form.answers.especialidad"
                        maxlength="250"
                    />
                </label>
                <template v-if="showExperience">
                    <h3 class="form-section">
                        Experiencia profesional y docente
                    </h3>
                    <p class="footnote">
                        Los periodos superpuestos se cuentan una sola vez. Deja
                        la fecha de fin vacía si continúas en el puesto. El
                        cálculo se limita a la fecha de corte.
                    </p>
                    <div
                        v-for="(e, i) in form.experience"
                        :key="e.id"
                        class="entry-card"
                    >
                        <div class="row between">
                            <b>Periodo {{ i + 1 }}</b
                            ><button
                                type="button"
                                class="text-link"
                                @click="form.experience.splice(i, 1)"
                            >
                                Quitar
                            </button>
                        </div>
                        <div class="form-grid">
                            <label
                                >Institución<input
                                    v-model="e.institution"
                                    required
                                    maxlength="200" /></label
                            ><label
                                >Cargo o función<input
                                    v-model="e.position"
                                    required
                                    maxlength="200" /></label
                            ><label
                                >Tipo<select v-model="e.type">
                                    <option value="profesional">
                                        Profesional
                                    </option>
                                    <option value="docente">Docente</option>
                                </select></label
                            ><label
                                >Desde<input
                                    v-model="e.start_date"
                                    type="date"
                                    required
                                    :max="report.cutoff" /></label
                            ><label
                                >Hasta (vacío si continúa)<input
                                    v-model="e.end_date"
                                    type="date"
                                    :max="report.cutoff"
                                    :min="e.start_date"
                            /></label>
                        </div>
                    </div>
                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        @click="experience"
                    >
                        <Icon name="Plus" :size="15" />Añadir periodo de
                        servicio
                    </button>
                </template>
                <template v-if="showTraining">
                    <h3 class="form-section">Capacitaciones</h3>
                    <div
                        v-for="(c, i) in form.training"
                        :key="c.id"
                        class="entry-card"
                    >
                        <div class="row between">
                            <b>Capacitación {{ i + 1 }}</b
                            ><button
                                type="button"
                                class="text-link"
                                @click="form.training.splice(i, 1)"
                            >
                                Quitar
                            </button>
                        </div>
                        <div class="form-grid">
                            <label
                                >Curso o capacitación<input
                                    v-model="c.name"
                                    required
                                    maxlength="250" /></label
                            ><label
                                >Institución emisora<input
                                    v-model="c.institution"
                                    required
                                    maxlength="200" /></label
                            ><label
                                >Fecha del certificado<input
                                    v-model="c.date"
                                    type="date"
                                    required
                                    :max="report.cutoff" /></label
                            ><label
                                >Horas acreditadas<input
                                    v-model.number="c.hours"
                                    type="number"
                                    min="1"
                                    max="5000"
                                    required
                            /></label>
                        </div>
                    </div>
                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        @click="training"
                    >
                        <Icon name="Plus" :size="15" />Añadir capacitación
                    </button>
                </template>
                <div v-if="specificFields.length" class="form-section">
                    <h3>Requisitos específicos de la plaza</h3>
                    <label v-for="f in specificFields" :key="f.key"
                        >{{ f.label }}
                        <small>{{
                            f.required ? "Obligatorio" : "Opcional"
                        }}</small
                        ><select
                            v-if="f.type === 'select'"
                            v-model="form.answers[f.key]"
                        >
                            <option value="">Seleccionar</option>
                            <option v-for="option in f.options" :key="option">
                                {{ option }}
                            </option></select
                        ><input
                            v-else
                            v-model="form.answers[f.key]"
                            :type="f.type === 'text' ? 'text' : f.type"
                            :maxlength="f.type === 'text' ? 1000 : undefined"
                    /></label>
                </div>
                <section v-if="licenseRequired" class="form-section">
                    <h3>Colegiatura y habilitación profesional</h3>
                    <label class="check-label">
                        <input
                            type="checkbox"
                            v-model="form.answers.colegiatura"
                            true-value="Sí, habilitado"
                            false-value=""
                        />
                        Confirmo que mi colegiatura está habilitada y vigente
                    </label>
                    <p v-if="editable" class="muted mt-2">
                        <template v-if="!canUploadProfileEvidence"
                            >Guarda la declaración y comprueba los mínimos para
                            habilitar la carga del PDF.</template
                        >
                        <template v-else-if="profileEvidencePending"
                            >Adjunta la constancia en PDF para continuar al
                            Fólder A.</template
                        >
                        El jurado verificará su vigencia.
                    </p>
                    <slot name="license-document" />
                </section>
            </fieldset>
            <div
                v-if="editable && licenseRequired"
                class="row wrap form-section"
            >
                <button
                    v-if="!canUploadProfileEvidence"
                    type="submit"
                    class="btn btn-primary"
                    :disabled="form.processing"
                >
                    Guardar declaración
                </button>
                <button
                    v-else-if="!profileEvidencePending"
                    type="button"
                    class="btn btn-primary"
                    @click="emit('continue')"
                >
                    Continuar al Fólder A <Icon name="ArrowRight" :size="16" />
                </button>
            </div>
            <div v-else-if="editable" class="row wrap form-section">
                <button
                    type="submit"
                    class="btn btn-outline"
                    :disabled="form.processing"
                >
                    Guardar y comprobar</button
                ><button
                    type="submit"
                    value="documents"
                    class="btn btn-primary"
                    :disabled="form.processing"
                >
                    Guardar y continuar al Fólder A
                    <Icon name="ArrowRight" :size="16" />
                </button>
            </div>
        </form>
        <ScreeningSummary :report="report" />
        <p v-if="form.isDirty" class="notice">
            Guarda los cambios para comprobar los requisitos antes de continuar.
        </p>
    </section>
</template>
