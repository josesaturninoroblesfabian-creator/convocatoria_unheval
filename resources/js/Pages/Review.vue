<script setup>
import { ref, computed } from "vue";
import { useForm, Link } from "@inertiajs/vue3";
import AppLayout from "../Layouts/AppLayout.vue";
import Icon from "../Components/Icon.vue";
import PdfViewer from "../Components/PdfViewer.vue";
import ScreeningSummary from "../Components/ScreeningSummary.vue";
import NombramientoEvaluation from "../Components/NombramientoEvaluation.vue";
import Badge from "../Components/Badge.vue";
import Errors from "../Components/Errors.vue";
import { academicCredentialLabels } from "../lib/screening";
import { url, date, label, shortRef } from "../lib/ui";
const props = defineProps({
    application: Object,
    screening: Object,
    verifiedScreening: Object,
    documentRequirements: Array,
    requiresAcademicConfirmation: Boolean,
    canReview: Boolean,
    ownEvaluation: Object,
    evaluationCount: Number,
    juryCount: Number,
    evaluationTemplate: Object,
    evaluationProgress: Object,
    phaseOpen: Boolean,
    meritCriteria: Object,
    appeals: Array,
});
const usesCredentials = computed(
    () => !!props.screening?.rules?.academic_credentials,
);
const profileAnswers = computed(() =>
    Object.entries(props.application.form_data?.answers ?? {}).filter(
        ([key]) => key !== "colegiatura",
    ),
);
const reviewsLicenseIndividually = computed(() =>
    props.documentRequirements.some(
        ({ key, required }) =>
            ["habilitacion", "campo_colegiatura"].includes(key) &&
            (required ||
                props.application.documents.some(
                    (document) => document.requirement_key === key,
                )),
    ),
);
const aptitudeGroups = computed(() =>
    [
        {
            title: "Fólder A · Documentos de inscripción",
            items: props.documentRequirements.filter(
                (requirement) => requirement.section === "administrativos",
            ),
        },
        {
            title: "Fólder B · Sustentos del perfil",
            items: props.documentRequirements.filter(
                (requirement) => requirement.section !== "administrativos",
            ),
        },
    ].filter((group) => group.items.length),
);
const selected = ref(props.application.documents[0]?.id);
const eligibility = useForm({
    notes: "",
    ...(props.requiresAcademicConfirmation
        ? { academic_profile_confirmed: "" }
        : {}),
    documents: Object.fromEntries(
        props.application.documents.map((d) => [d.id, ""]),
    ),
    document_notes: {},
});
const evaluation = useForm({
    scores: Object.fromEntries(
        props.application.recruitment_call.rubric.map((r) => [
            r.key,
            props.ownEvaluation?.scores[r.key] ?? "",
        ]),
    ),
    notes: props.ownEvaluation?.notes || "",
});
const confirming = ref(false);
const canWrite = computed(
    () =>
        props.canReview &&
        props.phaseOpen &&
        props.application.recruitment_call.status === "EN_EVALUACION",
);
const reviewStep = computed(() => {
    if (props.application.status === "RECIBIDA") {
        return {
            title: "1. Verificar requisitos",
            detail: "Contrasta los datos declarados con los PDF y registra la aptitud.",
        };
    }
    if (props.application.status === "NO_APTO") {
        return {
            title: "Revisión de aptitud cerrada",
            detail: "Consulta el motivo registrado en el expediente.",
        };
    }
    if (props.evaluationProgress?.stage === "EXTERNA") {
        return {
            title: "2. Evaluación externa",
            detail: "La comisión revisa los méritos y confirma la misma hoja de puntajes.",
        };
    }
    if (props.evaluationProgress?.stage === "INTERNA") {
        return {
            title: "3. Evaluación interna",
            detail: "Cada jurado califica los criterios de sílabo, clase modelo y entrevista.",
        };
    }
    if (props.application.status === "EVALUADA") {
        return {
            title: "Evaluación cerrada",
            detail: "Consulta el resultado registrado para este expediente.",
        };
    }
    return {
        title: "Calificar expediente",
        detail: "Registra los puntajes sustentados en los documentos del expediente.",
    };
});
const total = computed(() =>
    Object.values(evaluation.scores)
        .reduce((s, n) => s + Number(n || 0), 0)
        .toFixed(3),
);
const hasCalculatedCriteria = computed(() =>
    props.application.recruitment_call.rubric.some((r) =>
        ["formacion", "experiencia", "capacitacion"].includes(r.key),
    ),
);
const academicRequirements = computed(() =>
    (props.application.vacancy.requirements ?? []).filter((requirement) =>
        ["titulo", "grado", "bachiller"].includes(requirement.key),
    ),
);
const hasStructuredFormData = computed(() => {
    const fd = props.application.form_data;
    if (!fd) return false;
    return Boolean(
        fd.credentials?.length ||
        fd.professional_title ||
        fd.degree ||
        fd.bachelor_date ||
        fd.experience?.length ||
        fd.training?.length ||
        (fd.answers && Object.keys(fd.answers).length),
    );
});
function markAllDocumentsCompliant() {
    for (const d of props.application.documents) {
        eligibility.documents[d.id] = "CUMPLE";
    }
    if (props.requiresAcademicConfirmation) {
        eligibility.academic_profile_confirmed = true;
    }
    if (!eligibility.notes) {
        eligibility.notes =
            "Credenciales base y sustentos del Fólder A verificados conforme al perfil.";
    }
}
const calculatedScreening = computed(
    () =>
        props.verifiedScreening ??
        (usesCredentials.value ? null : props.screening),
);
function useCalculatedScores() {
    const report = calculatedScreening.value;
    if (!report) return;

    const values = {
        formacion: report.academic_points,
        experiencia: report.experience_points,
        capacitacion: report.training_points,
    };
    const applicable = props.application.recruitment_call.rubric.filter((r) =>
        Object.hasOwn(values, r.key),
    );
    if (applicable.some((r) => Number(values[r.key]) > Number(r.max))) {
        evaluation.setError(
            "scores",
            "Los puntos calculados superan el máximo de algún rubro. Revisa la configuración y asigna la nota sustentada.",
        );
        return;
    }
    for (const criterion of applicable)
        evaluation.scores[criterion.key] = values[criterion.key];
    evaluation.clearErrors("scores");
}
function aptitude() {
    eligibility.post(url(`/expedientes/${props.application.id}/aptitud`), {
        preserveScroll: true,
    });
}
function grade() {
    evaluation.post(url(`/expedientes/${props.application.id}/evaluacion`), {
        preserveScroll: true,
        onSuccess: () => (confirming.value = false),
    });
}
const appealLabels = {
    reconsideracion: "Reconsideración",
    apelacion: "Apelación",
};
const stageLabels = {
    aptitude: "Resultados de aptitud",
    external: "Aspectos externos",
};
const resolveAppeal = useForm({ decision: "" });
const resolvingAppeal = ref(null);
function openResolve(appeal) {
    resolvingAppeal.value = appeal;
    resolveAppeal.decision = "";
}
function submitResolve() {
    resolveAppeal.post(
        url(`/impugnaciones/${resolvingAppeal.value.id}/resolver`),
        {
            preserveScroll: true,
            onSuccess: () => (resolvingAppeal.value = null),
        },
    );
}
</script>
<template>
    <AppLayout
        title="Revisión de expediente"
        :subtitle="'Expediente ' + shortRef(application.reference)"
        ><template #actions
            ><Badge :value="application.status" /><Link
                :href="
                    url(
                        '/expedientes?call=' +
                            application.recruitment_call_id +
                            '&sort=recent',
                    )
                "
                class="btn btn-outline btn-sm"
                ><Icon name="ArrowLeft" :size="16" />Expedientes de la
                convocatoria</Link
            ></template
        >
        <div v-if="application.recruitment_call.is_demo" class="demo-notice">
            <Icon name="CircleAlert" :size="18" /> Evaluación de demostración.
            No genera resultados oficiales.
        </div>
        <section class="panel reviewer-profile">
            <div>
                <h2>{{ application.applicant_snapshot?.name }}</h2>
                <p>
                    {{ application.vacancy.school }} · AIRHSP
                    {{ application.vacancy.airhsp }}
                </p>
            </div>
            <div>
                <small>Recibido</small
                ><b>{{ date(application.submitted_at, true) }}</b>
            </div>
        </section>
        <div class="notice row between wrap">
            <div>
                <b>{{ reviewStep.title }}</b>
                <p>{{ reviewStep.detail }}</p>
            </div>
            <a href="#revision-etapa" class="btn btn-outline btn-sm"
                >Ir a la etapa actual</a
            >
        </div>
        <ScreeningSummary :report="screening" />
        <ScreeningSummary
            v-if="verifiedScreening"
            :report="verifiedScreening"
            verified
        />
        <section v-if="hasStructuredFormData" class="panel">
            <h3>Datos declarados y sustentos a comprobar</h3>
            <p
                v-if="screening.rules?.professional_title_requirement"
                class="muted"
            >
                Título solicitado ·
                {{ screening.rules.professional_title_requirement }}
            </p>
            <p v-if="screening.rules?.specialty_requirement" class="muted">
                Especialidad solicitada ·
                {{ screening.rules.specialty_requirement }}
            </p>
            <template v-if="application.form_data.credentials?.length">
                <template v-if="academicRequirements.length">
                    <h4>Perfil académico de la plaza</h4>
                    <div
                        v-for="requirement in academicRequirements"
                        :key="requirement.key"
                        class="schedule-row"
                    >
                        <span>{{ requirement.label }}</span>
                        <b>{{
                            requirement.required ? "Obligatorio" : "Opcional"
                        }}</b>
                    </div>
                </template>
                <h4>Grados, títulos y especialidades</h4>
                <div
                    v-for="credential in application.form_data.credentials"
                    :key="credential.id"
                    class="schedule-row"
                >
                    <span>
                        {{ academicCredentialLabels[credential.kind] }} ·
                        {{ credential.name }} · {{ credential.institution }}
                    </span>
                    <b>{{ credential.awarded_at }}</b>
                </div>
            </template>
            <p v-else>
                Título: {{ application.form_data.professional_title }} · Grado:
                {{ application.form_data.degree }} · Bachiller:
                {{ application.form_data.bachelor_date }}
            </p>
            <div
                v-for="period in application.form_data.experience"
                :key="period.id"
                class="schedule-row"
            >
                <span
                    >{{ period.institution }} · {{ period.position }} ({{
                        period.type
                    }})</span
                ><b
                    >{{ period.start_date }} —
                    {{ period.end_date || "Actualidad" }}</b
                >
            </div>
            <div
                v-for="course in application.form_data.training"
                :key="course.id"
                class="schedule-row"
            >
                <span>{{ course.name }} · {{ course.institution }}</span
                ><b>{{ course.hours }} horas · {{ course.date }}</b>
            </div>
            <div
                v-for="[key, answer] in profileAnswers"
                :key="key"
                class="schedule-row"
            >
                <span>{{
                    (key === "especialidad" &&
                    screening.rules?.specialty_requirement
                        ? "Especialidad declarada"
                        : null) ||
                    application.vacancy.screening_rules?.fields?.find(
                        (f) => f.key === key,
                    )?.label ||
                    key
                }}</span
                ><b>{{ answer }}</b>
            </div>
        </section>
        <section v-if="appeals?.length" class="panel">
            <div class="panel-heading">
                <Icon name="CircleAlert" />
                <h2>Recursos impugnatorios</h2>
            </div>
            <div
                v-for="appeal in appeals"
                :key="appeal.id"
                class="schedule-row"
            >
                <div>
                    <b
                        >{{ appealLabels[appeal.type] }} ·
                        {{ stageLabels[appeal.stage] }}</b
                    >
                    <small class="block muted">{{ appeal.grounds }}</small>
                    <small v-if="appeal.decision" class="block"
                        >Resolución: {{ appeal.decision }}</small
                    >
                </div>
                <Badge :value="appeal.status" />
                <button
                    v-if="appeal.status === 'PENDIENTE' && canReview"
                    type="button"
                    class="btn btn-outline btn-sm"
                    @click="openResolve(appeal)"
                >
                    Resolver
                </button>
            </div>
            <p v-if="!appeals.length" class="muted">
                El postulante no ha presentado recursos impugnatorios.
            </p>
        </section>
        <div class="review-split">
            <section class="pdf-panel">
                <div class="pdf-toolbar">
                    <Icon name="FileText" /><select
                        v-model="selected"
                        aria-label="Documento a revisar"
                    >
                        <option
                            v-for="d in application.documents"
                            :key="d.id"
                            :value="d.id"
                        >
                            {{ d.name }}
                        </option></select
                    ><a
                        v-if="selected"
                        :href="url('/documentos/' + selected)"
                        target="_blank"
                        rel="noopener"
                        class="icon-btn"
                        aria-label="Abrir documento en otra pestaña"
                        ><Icon name="ExternalLink" :size="18"
                    /></a>
                </div>
                <PdfViewer
                    v-if="selected"
                    :key="selected"
                    :src="url('/documentos/' + selected)"
                />
                <div v-else class="empty-state">
                    El expediente no tiene archivos adjuntos.
                </div>
            </section>
            <aside id="revision-etapa" class="panel evaluation-panel">
                <div class="panel-heading">
                    <Icon name="ClipboardCheck" />
                    <h2>
                        {{
                            application.status === "RECIBIDA"
                                ? "Verificación de requisitos"
                                : "Calificación por rubros"
                        }}
                    </h2>
                </div>
                <div v-if="!canWrite" class="notice">
                    {{
                        canReview
                            ? "Verifica el cronograma y la publicación de la etapa anterior para continuar."
                            : "Vista de seguimiento. La revisión corresponde a los jurados asignados."
                    }}
                </div>
                <Errors
                    :errors="{ ...eligibility.errors, ...evaluation.errors }"
                />
                <form
                    v-if="application.status === 'RECIBIDA'"
                    @submit.prevent="aptitude"
                >
                    <p class="muted">
                        Revisa cada archivo y registra el resultado.
                        <template v-if="usesCredentials">
                            La aptitud se determina con los requisitos de la
                            plaza y las credenciales que resulten acreditadas.
                        </template>
                        <template v-else>
                            Si un sustento obligatorio no cumple, el expediente
                            queda como no apto.
                        </template>
                    </p>
                    <button
                        v-if="
                            canWrite &&
                            application.documents.length &&
                            !reviewsLicenseIndividually
                        "
                        type="button"
                        class="btn btn-outline btn-sm full"
                        @click="markAllDocumentsCompliant"
                    >
                        Marcar todos los sustentos como Cumple
                    </button>
                    <section
                        v-for="group in aptitudeGroups"
                        :key="group.title"
                        class="form-section"
                    >
                        <h3>{{ group.title }}</h3>
                        <div
                            v-for="r in group.items"
                            :key="r.key"
                            class="eligibility-item"
                        >
                            <b>{{ r.label }}</b>
                            <p v-if="r.detail" class="muted">{{ r.detail }}</p>
                            <small>{{
                                r.required_for_aptitude === false
                                    ? "Sustento del perfil"
                                    : r.required
                                      ? "Obligatorio"
                                      : "Opcional"
                            }}</small
                            ><template
                                v-for="d in application.documents.filter(
                                    (d) => d.requirement_key === r.key,
                                )"
                                :key="d.id"
                                ><button
                                    type="button"
                                    class="text-link"
                                    @click="selected = d.id"
                                >
                                    Ver sustento
                                    <Icon name="Eye" :size="14" /></button
                                ><select
                                    v-model="eligibility.documents[d.id]"
                                    required
                                    :disabled="!canWrite"
                                    :aria-label="'Veredicto: ' + r.label"
                                >
                                    <option value="" disabled>
                                        Selecciona el resultado
                                    </option>
                                    <option value="CUMPLE">Cumple</option>
                                    <option value="NO_CUMPLE">No cumple</option>
                                </select>
                                <label
                                    v-if="
                                        eligibility.documents[d.id] ===
                                        'NO_CUMPLE'
                                    "
                                >
                                    Observación del documento (opcional)
                                    <textarea
                                        v-model="
                                            eligibility.document_notes[d.id]
                                        "
                                        maxlength="3000"
                                        rows="2"
                                        :disabled="!canWrite"
                                    ></textarea>
                                </label> </template
                            ><span
                                v-if="
                                    !application.documents.some(
                                        (d) => d.requirement_key === r.key,
                                    )
                                "
                                class="muted"
                                >Sin archivo adjunto</span
                            >
                        </div>
                    </section>
                    <label v-if="requiresAcademicConfirmation">
                        ¿El título, el grado y la especialidad, cuando
                        corresponde, acreditan el perfil de la plaza?
                        <select
                            v-model="eligibility.academic_profile_confirmed"
                            :disabled="!canWrite"
                            required
                        >
                            <option value="" disabled>
                                Selecciona el resultado
                            </option>
                            <option :value="true">Cumple</option>
                            <option :value="false">No cumple</option>
                        </select>
                    </label>
                    <label
                        >Motivación de la decisión<textarea
                            v-model="eligibility.notes"
                            required
                            minlength="5"
                            maxlength="3000"
                            rows="3"
                            :disabled="!canWrite"
                            placeholder="Explica el resultado de la revisión."
                        ></textarea></label
                    ><button
                        v-if="canWrite"
                        class="btn btn-primary full"
                        :disabled="eligibility.processing"
                    >
                        Cerrar revisión de aptitud
                    </button>
                </form>
                <div
                    v-else-if="application.status === 'NO_APTO'"
                    class="notice notice-error"
                >
                    <strong>Expediente no apto</strong>
                    <p>{{ application.review_notes }}</p>
                </div>
                <NombramientoEvaluation
                    v-else-if="evaluationTemplate"
                    :key="application.id"
                    :application-id="application.id"
                    :category="label(application.vacancy.category)"
                    :template="evaluationTemplate"
                    :progress="evaluationProgress"
                    :own-evaluation="ownEvaluation"
                    :merits="application.form_data?.merits ?? []"
                    :merit-criteria="meritCriteria"
                    :documents="application.documents"
                    :document-requirements="documentRequirements"
                    @view-document="selected = $event"
                    :can-write="canWrite && application.status === 'APTO'"
                />
                <form v-else-if="canReview" @submit.prevent="confirming = true">
                    <div class="notice">
                        <strong
                            >{{ evaluationCount }} de {{ juryCount }} jurados
                            han cerrado su evaluación.</strong
                        >
                        <p>
                            Las calificaciones individuales de otros jurados se
                            mantienen privadas. Los resultados consolidados se
                            publican al finalizar el proceso.
                        </p>
                    </div>
                    <button
                        v-if="
                            canWrite &&
                            !ownEvaluation &&
                            calculatedScreening?.enabled &&
                            hasCalculatedCriteria &&
                            application.status === 'APTO'
                        "
                        type="button"
                        class="btn btn-outline full"
                        @click="useCalculatedScores"
                    >
                        {{
                            usesCredentials
                                ? "Usar cálculo con los sustentos verificados"
                                : "Usar cálculo de formación, experiencia y capacitación"
                        }}
                    </button>
                    <p
                        v-if="
                            calculatedScreening?.enabled &&
                            hasCalculatedCriteria
                        "
                        class="footnote"
                    >
                        El cálculo solo rellena tu borrador de calificación.
                        Puedes corregirlo según los documentos. La clase y la
                        entrevista se califican por separado.
                    </p>
                    <label
                        v-for="r in application.recruitment_call.rubric"
                        :key="r.key"
                        class="score-input"
                        ><span
                            >{{ r.name
                            }}<small>Máximo {{ r.max }} puntos</small></span
                        ><input
                            v-model="evaluation.scores[r.key]"
                            type="number"
                            min="0"
                            :max="r.max"
                            step="0.001"
                            required
                            :disabled="
                                !canWrite ||
                                !!ownEvaluation ||
                                application.status === 'EVALUADA'
                            "
                    /></label>
                    <div class="score-total">
                        <span>Mi puntaje total</span><b>{{ total }}</b>
                    </div>
                    <label
                        >Fundamento de la calificación<textarea
                            v-model="evaluation.notes"
                            required
                            minlength="5"
                            rows="3"
                            maxlength="3000"
                            :disabled="
                                !canWrite ||
                                !!ownEvaluation ||
                                application.status === 'EVALUADA'
                            "
                        ></textarea></label
                    ><button
                        v-if="
                            canWrite &&
                            !ownEvaluation &&
                            application.status === 'APTO'
                        "
                        class="btn btn-primary full"
                        :disabled="evaluation.processing"
                    >
                        Revisar y cerrar calificación
                    </button>
                    <div v-if="ownEvaluation" class="notice notice-success">
                        Tu calificación quedó cerrada el
                        {{ date(ownEvaluation.closed_at, true) }}.
                    </div>
                </form>
                <div v-else class="notice">
                    <strong
                        >{{ evaluationCount }} de {{ juryCount }} jurados han
                        cerrado su evaluación.</strong
                    >
                    <p>
                        Las notas individuales son privadas. Puedes consultar el
                        resultado consolidado cuando se publique el cierre del
                        proceso.
                    </p>
                    <p v-if="application.review_notes">
                        Revisión de aptitud: {{ application.review_notes }}
                    </p>
                </div>
            </aside>
        </div>
        <div
            v-if="confirming"
            class="modal-backdrop"
            @click.self="confirming = false"
        >
            <section class="modal">
                <h2>Cerrar mi calificación</h2>
                <p>
                    Tu puntaje de <strong>{{ total }}</strong> se guardará y no
                    podrá ser editado en esta versión.
                </p>
                <Errors :errors="evaluation.errors" />
                <div class="row end">
                    <button class="btn btn-outline" @click="confirming = false">
                        Volver a revisar</button
                    ><button
                        class="btn btn-primary"
                        :disabled="evaluation.processing"
                        @click="grade"
                    >
                        Confirmar calificación
                    </button>
                </div>
            </section>
        </div>
        <div
            v-if="resolvingAppeal"
            class="modal-backdrop"
            @click.self="resolvingAppeal = null"
        >
            <form class="modal" @submit.prevent="submitResolve">
                <h2>Resolver recurso impugnatorio</h2>
                <p>
                    {{ appealLabels[resolvingAppeal.type] }}
                    · {{ stageLabels[resolvingAppeal.stage] }}
                </p>
                <p class="muted">{{ resolvingAppeal.grounds }}</p>
                <Errors :errors="resolveAppeal.errors" />
                <label
                    >Resolución motivada
                    <textarea
                        v-model="resolveAppeal.decision"
                        required
                        minlength="5"
                        maxlength="3000"
                        rows="4"
                    ></textarea>
                </label>
                <div class="row end">
                    <button
                        type="button"
                        class="btn btn-outline"
                        @click="resolvingAppeal = null"
                    >
                        Cancelar
                    </button>
                    <button
                        class="btn btn-primary"
                        :disabled="resolveAppeal.processing"
                    >
                        Registrar resolución
                    </button>
                </div>
            </form>
        </div></AppLayout
    >
</template>
