<script setup>
import { computed, nextTick, onMounted, ref, watch } from "vue";
import { Link, useForm } from "@inertiajs/vue3";
import AppLayout from "../Layouts/AppLayout.vue";
import Errors from "../Components/Errors.vue";
import EditorSaveActions from "../Components/EditorSaveActions.vue";
import Icon from "../Components/Icon.vue";
import ScreeningEditor from "../Components/ScreeningEditor.vue";
import { date, label, url } from "../lib/ui";
import { defaultScreeningRules, screeningRecordId } from "../lib/screening";

const props = defineProps({
    call: Object,
    vacancy: Object,
    contractHours: Object,
    academicCatalog: Object,
    hasEvaluation: Boolean,
    folderBRubrics: { type: Object, default: () => ({}) },
    usesLegacyScreeningScores: Boolean,
    curriculumRequirementKeys: { type: Array, default: () => [] },
    configuredRequirements: { type: Array, default: () => [] },
    folderAGuide: { type: Array, default: () => [] },
    requirementsSaved: Boolean,
    maxRequirements: Number,
});
const firstVacancy = computed(() => !props.call);
const callPath = computed(() =>
    props.call
        ? "/gestion/convocatorias/" + props.call.id
        : "/gestion/convocatorias",
);
const vacancyPath = computed(() => "/gestion/plazas/" + props.vacancy?.id);
const evaluationPoints = new Intl.NumberFormat("es-PE", {
    maximumFractionDigits: 3,
});
const newCourse = () => ({ code: "", name: "", ht: 0, hp: 0 });
const form = useForm({
    ...(!props.call
        ? {
              modality: "NOMBRAMIENTO",
              disclosure_starts_at: "",
              disclosure_ends_at: "",
              opens_at: "",
              closes_at: "",
              is_demo: true,
          }
        : {}),
    faculty: props.vacancy?.faculty ?? "",
    school: props.vacancy?.school ?? "",
    airhsp: props.vacancy?.airhsp ?? "",
    cap: props.vacancy?.cap ?? "",
    category:
        props.vacancy?.category ??
        (props.call?.modality === "CONTRATO" ? "" : "AUXILIAR"),
    dedication: props.vacancy?.dedication ?? "TIEMPO COMPLETO",
    weekly_hours: props.vacancy?.weekly_hours ?? 40,
    description: props.vacancy?.description ?? "",
    professional_profile: props.vacancy?.professional_profile ?? "",
    courses: props.vacancy
        ? (props.vacancy.courses ?? []).map((course) => ({ ...course }))
        : [newCourse()],
    schedule: (props.vacancy?.schedule ?? []).map((event) => ({ ...event })),
});
const contract = computed(
    () => (props.call?.modality ?? form.modality) === "CONTRATO",
);
const faculties = computed(() => {
    const options = Object.keys(props.academicCatalog);
    const savedFaculty = props.vacancy?.faculty;
    return savedFaculty ? [...new Set([...options, savedFaculty])] : options;
});
const schools = computed(() => {
    const options = props.academicCatalog[form.faculty] ?? [];
    if (form.faculty === props.vacancy?.faculty && props.vacancy.school) {
        return [...new Set([...options, props.vacancy.school])];
    }
    return options;
});
function selectFaculty(event) {
    form.faculty = event.target.value;
    form.school = schools.value.length === 1 ? schools.value[0] : "";
    form.clearErrors("faculty", "school");
}
const hours = computed(() => props.contractHours[form.category]);
const rowKeys = {
    courses: form.courses.map(screeningRecordId),
    schedule: form.schedule.map(screeningRecordId),
};
const reviewStages = {
    aptitude: "Revisión de aptitud",
    external: "Evaluación de aspectos externos",
    internal: "Evaluación de aspectos internos",
};
const pendingStages = computed(() =>
    Object.entries(reviewStages).filter(
        ([stage]) => !form.schedule.some((event) => event.stage === stage),
    ),
);
const noticeTypes = [
    { label: "Publicación de aptos y no aptos" },
    { label: "Publicación de aspectos externos" },
    { label: "Clase modelo y entrevista", purpose: "citacion" },
    { label: "Publicación de resultados finales" },
    { label: "Presentación de impugnaciones", purpose: "reclamo" },
    { label: "Informe final de la comisión" },
    { label: "Aprobación por el Consejo de Facultad" },
    { label: "Remisión del acuerdo al Consejo Universitario" },
    { label: "Acuerdo del Consejo Universitario" },
];
const selectedNotice = ref("");
const scheduleGroups = computed(() => {
    const entries = form.schedule.map((event, index) => ({ event, index }));
    const phases = Object.keys(reviewStages);
    return [
        {
            name: "Ventanas de evaluación del jurado",
            entries: entries
                .filter(({ event }) => event.stage)
                .sort(
                    (a, b) =>
                        phases.indexOf(a.event.stage) -
                        phases.indexOf(b.event.stage),
                ),
        },
        {
            name: "Avisos y actividades informativas",
            entries: entries.filter(({ event }) => !event.stage),
        },
    ];
});
function addScheduleEvent(label = "", stage = null, purpose = null) {
    addRow("schedule", {
        label,
        stage,
        purpose,
        starts_at: "",
        ends_at: "",
        detail: "",
    });
}
function addNotice() {
    const notice = noticeTypes.find(
        (item) => item.label === selectedNotice.value,
    );
    addScheduleEvent(notice?.label, null, notice?.purpose);
    selectedNotice.value = "";
}
const attachment = useForm({ name: "", file: null });
const addingDocument = ref(false);
const documentName = ref(null);
const showAttachmentForm = computed(
    () => props.vacancy?.public_documents.length === 0 || addingDocument.value,
);
const step = ref(1);
const editingFicha = ref(!props.vacancy);
const editingAptitude = ref(false);
const totalSteps = 4;
const stepTitles = [
    "Identificación",
    "Carga académica",
    "Perfil profesional",
    "Cronograma",
];
function nextStep() {
    if (step.value < totalSteps) {
        step.value += 1;
        window.scrollTo({ top: 0, behavior: "smooth" });
    }
}
function prevStep() {
    if (step.value > 1) {
        step.value -= 1;
        window.scrollTo({ top: 0, behavior: "smooth" });
    }
}
const initialScreening = props.vacancy?.screening_rules;
const aptitude = useForm({
    requirements: props.configuredRequirements.map((item) => ({
        ...item,
    })),
    screening_rules: initialScreening
        ? {
              ...defaultScreeningRules(),
              ...initialScreening,
              require_professional_license: false,
              degree_points: {
                  ...defaultScreeningRules().degree_points,
                  ...(initialScreening.degree_points ?? {}),
              },
              fields: (initialScreening.fields ?? [])
                  .filter((field) => field.key !== "colegiatura")
                  .map((field) => ({
                      ...field,
                      options: [...(field.options ?? [])],
                  })),
          }
        : {
              ...defaultScreeningRules(),
              enabled: false,
              minimum_degree:
                  props.vacancy?.category === "PRINCIPAL"
                      ? "doctor"
                      : "maestro",
          },
});
const aptitudeStep = ref(1);
const aptitudeWizard = ref(null);
const aptitudeSteps = [
    { id: "configuracion-perfil", title: "Datos y perfil" },
    { id: "configuracion-folder-a", title: "Fólder A" },
    { id: "configuracion-folder-b", title: "Fólder B" },
];
const bonusKey = "bonificacion_discapacidad";
const licenseKey = "habilitacion";
const folderAKey = (key) => (key === "campo_colegiatura" ? licenseKey : key);
const folderAGuideEntries = new Map(
    props.folderAGuide.map((item, index) => [
        item.key,
        { ...item, number: index + 1 },
    ]),
);
const syllabusKey = "silabo_interno";
const isSyllabus = (key) =>
    key === "silabo" ||
    key === syllabusKey ||
    key.startsWith(`${syllabusKey}_`);
const curriculumKeys = computed(() => new Set(props.curriculumRequirementKeys));
const belongsToFolderB = (key) =>
    isSyllabus(key) || curriculumKeys.value.has(key);
const folderAPresets = computed(() => {
    const existing = new Set(
        aptitude.requirements.map((item) => folderAKey(item.key)),
    );
    const presets = props.folderAGuide.length
        ? props.folderAGuide
        : [
              {
                  key: licenseKey,
                  label: "Constancia de habilitación profesional vigente",
                  required: true,
              },
              {
                  key: bonusKey,
                  label: "Sustento de discapacidad para bonificación final",
                  required: false,
              },
          ];
    return presets.filter((item) => !existing.has(item.key));
});
function navigateAptitudeStep(number) {
    aptitudeStep.value = number;
    aptitudeWizard.value?.focus();
    aptitudeWizard.value?.scrollIntoView({ block: "start" });
}
onMounted(() => {
    if (props.vacancy && window.location.hash === "#configuracion-folder-b") {
        navigateAptitudeStep(3);
    }
});
function saveAptitude() {
    if (!editingAptitude.value || aptitude.processing) return;
    aptitude.put(url(vacancyPath.value + "/aptitud"), {
        preserveScroll: true,
        onSuccess: () => (editingAptitude.value = false),
        onError: (errors) => {
            const firstField = Object.keys(errors)[0];
            if (firstField?.startsWith("screening_rules")) {
                navigateAptitudeStep(1);
            } else if (firstField?.startsWith("requirements")) {
                const index = firstField.split(".")[1];
                const requirement = aptitude.requirements[index];
                navigateAptitudeStep(
                    requirement && belongsToFolderB(requirement.key) ? 3 : 2,
                );
            }
        },
    });
}
const documentSteps = computed(() => {
    const entries = aptitude.requirements.map((item, index) => ({
        item,
        index,
        guide: folderAGuideEntries.get(folderAKey(item.key)),
    }));
    const curriculum = entries.filter(({ item }) =>
        curriculumKeys.value.has(item.key),
    );

    return [
        {
            ...aptitudeSteps[1],
            number: 2,
            icon: "ClipboardCheck",
            syllabus: false,
            groups: [
                {
                    entries: entries.filter(
                        ({ item }) => !belongsToFolderB(item.key),
                    ),
                },
            ],
        },
        {
            ...aptitudeSteps[2],
            number: 3,
            icon: "BookOpen",
            syllabus: true,
            groups: [
                ...(curriculum.length
                    ? [
                          {
                              title: "Sustentos del perfil declarado",
                              entries: curriculum,
                          },
                      ]
                    : []),
                {
                    title: "Sílabos para aspectos internos",
                    entries: entries.filter(({ item }) => isSyllabus(item.key)),
                },
            ],
        },
    ];
});
const hasSyllabus = computed(() =>
    aptitude.requirements.some((item) => isSyllabus(item.key)),
);
const syllabusCourses = computed(() =>
    (props.vacancy?.courses ?? []).map((course, index) => ({
        key: `${syllabusKey}_curso_${index + 1}`,
        label: `Sílabo · ${course.code} · ${course.name}`,
        required: true,
    })),
);
const canLoadSyllabusCourses = computed(
    () =>
        !hasSyllabus.value &&
        syllabusCourses.value.length > 0 &&
        aptitude.requirements.length + syllabusCourses.value.length <=
            props.maxRequirements,
);
function addRequirement(preset, event) {
    aptitude.requirements.push(
        preset
            ? {
                  key: preset.key,
                  label: preset.label,
                  required: preset.required,
              }
            : { key: screeningRecordId(), label: "", required: true },
    );
    event.currentTarget.closest("details").open = false;
}
function addSyllabus() {
    aptitude.requirements.push({
        key: syllabusKey,
        label: "Sílabo o planeación didáctica",
        required: true,
    });
}
function loadFolderABase() {
    const retained = aptitude.requirements.filter(
        (item) =>
            item.key !== "solicitud" ||
            item.label !==
                "Solicitud de inscripción y declaraciones juradas (Fólder A)",
    );
    const existing = new Map(
        retained.map((item) => [folderAKey(item.key), item]),
    );
    const guide = props.folderAGuide.map(
        ({ key, label, required }) =>
            existing.get(key) ?? { key, label, required },
    );
    const remaining = retained.filter(
        (item) => !folderAGuideEntries.has(folderAKey(item.key)),
    );
    if (guide.length + remaining.length > props.maxRequirements) {
        aptitude.setError(
            "requirements",
            "Quita los requisitos sobrantes antes de cargar la lista completa.",
        );
        return;
    }
    aptitude.clearErrors("requirements");
    aptitude.requirements = [...guide, ...remaining];
}
const canOpenRubrics = computed(
    () =>
        !form.isDirty &&
        !aptitude.isDirty &&
        !aptitude.processing &&
        !attachment.file &&
        !attachment.processing,
);
const removing = useForm({});
const fileInput = ref(null);
const selectedDocument = ref(null);

watch(contract, (isContract) => {
    form.category = isContract ? "" : "AUXILIAR";
});

watch(
    () => form.dedication,
    (value) => {
        form.weekly_hours = value === "TIEMPO PARCIAL" ? 20 : 40;
    },
);

function addRow(section, row) {
    rowKeys[section].push(screeningRecordId());
    form[section].push(row);
}

function removeRow(section, index) {
    rowKeys[section].splice(index, 1);
    form[section].splice(index, 1);
}

function save() {
    if (!editingFicha.value || form.processing) return;
    const options = {
        preserveScroll: Boolean(props.vacancy),
        onError: (errors) => {
            const field = Object.keys(errors)[0]?.split(".")[0];
            step.value =
                {
                    courses: 2,
                    professional_profile: 3,
                    schedule: 4,
                    opens_at: 4,
                    closes_at: 4,
                    disclosure_starts_at: 4,
                    disclosure_ends_at: 4,
                }[field] ?? 1;
            nextTick(() =>
                document
                    .getElementById("vacancy-form-errors")
                    ?.scrollIntoView({ block: "start" }),
            );
        },
    };
    if (props.vacancy) {
        form.put(url(vacancyPath.value), {
            ...options,
            onSuccess: () => (editingFicha.value = false),
        });
    } else if (firstVacancy.value) {
        form.post(url("/gestion/convocatorias/primera-plaza"), options);
    } else {
        form.post(url(callPath.value + "/plazas"), options);
    }
}

function attach() {
    attachment.post(url(vacancyPath.value + "/documentos"), {
        preserveScroll: true,
        onSuccess: resetAttachment,
    });
}

function addDocument() {
    addingDocument.value = true;
    nextTick(() => documentName.value?.focus());
}

function resetAttachment() {
    attachment.resetAndClearErrors();
    if (fileInput.value) fileInput.value.value = "";
    addingDocument.value = false;
}

function removeDocument() {
    removing.delete(
        url(vacancyPath.value + "/documentos/" + selectedDocument.value.id),
        {
            preserveScroll: true,
            onSuccess: () => (selectedDocument.value = null),
        },
    );
}
</script>

<template>
    <AppLayout
        :title="
            firstVacancy
                ? 'Crear primera plaza'
                : vacancy
                  ? 'Ficha de la plaza'
                  : 'Crear plaza docente'
        "
        :subtitle="
            firstVacancy
                ? 'Nueva convocatoria · Ficha de la plaza'
                : 'Ficha y documentos · ' + call.code
        "
    >
        <template #actions>
            <Link :href="url(callPath)" class="btn btn-outline">
                <Icon name="ArrowLeft" :size="16" />
                {{
                    firstVacancy
                        ? "Volver a convocatorias"
                        : "Volver a la convocatoria"
                }}
            </Link>
            <Link
                v-if="vacancy"
                :href="url(vacancyPath + '/vista-previa')"
                class="btn btn-outline"
            >
                <Icon name="Eye" :size="16" /> Vista del postulante
            </Link>
        </template>

        <div class="notice">
            <strong v-if="firstVacancy"
                >Empieza por la plaza que se va a convocar</strong
            >
            <strong v-else
                >{{ label(call.modality) }} · {{ call.title }}</strong
            >
            <p v-if="firstVacancy">
                Al guardar esta ficha se crea la convocatoria en borrador. Luego
                podrás adjuntar los PDF, añadir otras plazas y configurar las
                rúbricas de evaluación.
            </p>
            <p v-else>
                Completa la ficha que verá el postulante. Las rúbricas de
                evaluación se configuran después de guardar la plaza.
            </p>
        </div>

        <nav aria-label="Pasos de la ficha" class="wizard-steps" role="tablist">
            <button
                v-for="(title, i) in stepTitles"
                :key="i"
                type="button"
                :class="{ active: step === i + 1, complete: step > i + 1 }"
                :aria-current="step === i + 1 ? 'step' : undefined"
                @click="step = i + 1"
            >
                <span>
                    <Icon v-if="step > i + 1" name="Check" :size="14" />
                    <template v-else>{{ i + 1 }}</template>
                </span>
                {{ title }}
            </button>
        </nav>

        <form
            class="editor-form"
            :novalidate="Boolean(vacancy)"
            @submit.prevent="save"
        >
            <div id="vacancy-form-errors" class="scroll-mt-6">
                <Errors :errors="form.errors" />
            </div>

            <fieldset
                :disabled="!editingFicha || form.processing"
                :class="{ 'saved-fields': !editingFicha }"
                class="m-0 min-w-0 border-0 p-0"
                aria-label="Datos guardados de la ficha de la plaza"
            >
                <section id="identificacion" v-show="step === 1" class="panel">
                    <div class="panel-heading">
                        <Icon name="BriefcaseBusiness" />
                        <h2>1. Identificación de la plaza</h2>
                    </div>
                    <div class="form-grid">
                        <label v-if="firstVacancy">
                            Modalidad docente
                            <select v-model="form.modality" required>
                                <option value="NOMBRAMIENTO">
                                    Nombramiento
                                </option>
                                <option value="CONTRATO">Contratación</option>
                            </select>
                        </label>
                        <label
                            >Facultad
                            <select
                                :value="form.faculty"
                                required
                                @change="selectFaculty"
                                @invalid="step = 1"
                            >
                                <option value="" disabled>
                                    Selecciona una facultad
                                </option>
                                <option
                                    v-for="faculty in faculties"
                                    :key="faculty"
                                    :value="faculty"
                                >
                                    {{ faculty }}
                                </option>
                            </select>
                        </label>
                        <label
                            >Escuela profesional
                            <select
                                v-model="form.school"
                                required
                                :disabled="!form.faculty"
                                @invalid="step = 1"
                            >
                                <option value="" disabled>
                                    {{
                                        form.faculty
                                            ? "Selecciona una escuela profesional"
                                            : "Selecciona primero la facultad"
                                    }}
                                </option>
                                <option
                                    v-for="school in schools"
                                    :key="school"
                                    :value="school"
                                >
                                    {{ school }}
                                </option>
                            </select>
                        </label>
                        <label
                            >Código de registro AIRHSP
                            <input
                                v-model="form.airhsp"
                                required
                                maxlength="30"
                                placeholder="000078"
                            />
                        </label>
                        <label
                            >Número CAP
                            <input
                                v-model="form.cap"
                                required
                                maxlength="30"
                                placeholder="318"
                            />
                        </label>
                        <label v-if="contract"
                            >Tipo y clasificación del contrato
                            <select v-model="form.category" required>
                                <option value="" disabled>
                                    Selecciona la clasificación
                                </option>
                                <option
                                    v-for="(weekly, code) in contractHours"
                                    :key="code"
                                    :value="code"
                                >
                                    {{ code }} · {{ weekly }} h ({{
                                        weekly / 2
                                    }}
                                    lectivas + {{ weekly / 2 }} no lectivas)
                                </option>
                            </select>
                        </label>
                        <template v-else>
                            <label
                                >Categoría docente
                                <select v-model="form.category" required>
                                    <option
                                        v-for="category in [
                                            'AUXILIAR',
                                            'ASOCIADO',
                                            'PRINCIPAL',
                                        ]"
                                        :key="category"
                                        :value="category"
                                    >
                                        {{ label(category) }}
                                    </option>
                                </select>
                            </label>
                            <label
                                >Dedicación
                                <select v-model="form.dedication" required>
                                    <option
                                        v-for="dedication in [
                                            'TIEMPO COMPLETO',
                                            'TIEMPO PARCIAL',
                                            'DEDICACIÓN EXCLUSIVA',
                                        ]"
                                        :key="dedication"
                                        :value="dedication"
                                    >
                                        {{ label(dedication) }}
                                    </option>
                                </select>
                            </label>
                            <label
                                >Horas semanales
                                <input
                                    v-model.number="form.weekly_hours"
                                    type="number"
                                    min="1"
                                    max="40"
                                    required
                                />
                            </label>
                        </template>
                    </div>
                    <p v-if="contract && hours" class="notice">
                        {{ hours }} horas semanales · {{ hours / 2 }} lectivas y
                        {{ hours / 2 }} no lectivas.
                    </p>
                    <label
                        >Descripción breve <small>Opcional</small>
                        <textarea
                            v-model="form.description"
                            maxlength="4000"
                            rows="3"
                            placeholder="Información complementaria sobre la plaza"
                        />
                    </label>
                </section>

                <section id="carga-academica" v-show="step === 2" class="panel">
                    <div class="panel-heading">
                        <Icon name="BookOpen" />
                        <h2>2. Carga académica</h2>
                    </div>
                    <p class="muted">
                        Registra los cursos, módulos o proyectos del cuadro
                        aprobado. HT son horas teóricas y HP son horas
                        prácticas.
                    </p>
                    <div
                        v-for="(course, index) in form.courses"
                        :key="rowKeys.courses[index]"
                        class="entry-card"
                    >
                        <div class="row between wrap">
                            <strong
                                >Curso, módulo o proyecto
                                {{ index + 1 }}</strong
                            >
                            <button
                                v-if="form.courses.length > 1"
                                type="button"
                                class="text-link"
                                @click="removeRow('courses', index)"
                            >
                                Quitar
                            </button>
                        </div>
                        <div class="form-grid">
                            <label
                                >Código
                                <input
                                    v-model="course.code"
                                    maxlength="30"
                                    required
                            /></label>
                            <label
                                >Denominación
                                <input
                                    v-model="course.name"
                                    maxlength="180"
                                    required
                            /></label>
                            <label
                                >Horas teóricas
                                <input
                                    v-model.number="course.ht"
                                    type="number"
                                    min="0"
                                    max="40"
                                    required
                            /></label>
                            <label
                                >Horas prácticas
                                <input
                                    v-model.number="course.hp"
                                    type="number"
                                    min="0"
                                    max="40"
                                    required
                            /></label>
                        </div>
                        <small
                            >Total del curso ·
                            {{ Number(course.ht) + Number(course.hp) }} h</small
                        >
                    </div>
                    <button
                        v-if="form.courses.length < 30"
                        type="button"
                        class="btn btn-outline btn-sm"
                        @click="addRow('courses', newCourse())"
                    >
                        <Icon name="Plus" :size="16" /> Añadir curso
                    </button>
                </section>

                <section
                    id="perfil-profesional"
                    v-show="step === 3"
                    class="panel"
                >
                    <div class="panel-heading">
                        <Icon name="GraduationCap" />
                        <h2>3. Perfil profesional</h2>
                    </div>
                    <p class="muted">
                        Escribe el perfil que figura en el cuadro aprobado, por
                        ejemplo la especialidad, el grado, la experiencia y la
                        habilitación cuando corresponda.
                    </p>
                    <label
                        >Perfil publicado
                        <textarea
                            v-model="form.professional_profile"
                            required
                            maxlength="6000"
                            rows="7"
                            placeholder="Escribe cada condición en una línea."
                        />
                    </label>
                </section>

                <section id="cronograma" v-show="step === 4" class="panel">
                    <div class="panel-heading">
                        <Icon name="CalendarDays" />
                        <h2>4. Cronograma de la plaza</h2>
                    </div>
                    <template v-if="firstVacancy">
                        <h3>Difusión de la convocatoria</h3>
                        <p class="muted">
                            Después de publicar la convocatoria, sus plazas
                            aparecen en el listado vigente a partir del inicio
                            de difusión. Las fechas se comparten con todas las
                            plazas. Hora de Perú.
                        </p>
                        <div class="form-grid">
                            <label
                                >Inicio de la difusión
                                <input
                                    v-model="form.disclosure_starts_at"
                                    type="datetime-local"
                                    required
                                />
                            </label>
                            <label
                                >Fin de la difusión
                                <input
                                    v-model="form.disclosure_ends_at"
                                    type="datetime-local"
                                    required
                                />
                            </label>
                        </div>
                        <h3 class="form-section">Inscripción digital</h3>
                        <p class="muted">
                            La inscripción debe quedar dentro del período de
                            difusión. El cierre bloquea el envío de expedientes.
                        </p>
                        <div class="form-grid">
                            <label
                                >Apertura de la inscripción
                                <input
                                    v-model="form.opens_at"
                                    type="datetime-local"
                                    required
                                />
                            </label>
                            <label
                                >Cierre de la inscripción
                                <input
                                    v-model="form.closes_at"
                                    type="datetime-local"
                                    required
                                />
                            </label>
                        </div>
                    </template>
                    <div v-else class="notice">
                        <p v-if="call.disclosure_starts_at">
                            <strong>Difusión de la convocatoria</strong><br />
                            Del {{ date(call.disclosure_starts_at, true) }} al
                            {{ date(call.disclosure_ends_at, true) }}. Hora de
                            Perú.
                        </p>
                        <strong>Inscripción digital de la convocatoria</strong
                        ><br />
                        Del {{ date(call.opens_at, true) }} al
                        {{ date(call.closes_at, true) }}. Hora de Perú.
                    </div>
                    <div
                        v-for="(group, groupIndex) in scheduleGroups"
                        :key="group.name"
                        class="form-section"
                    >
                        <h3>{{ group.name }}</h3>
                        <p class="muted" v-if="groupIndex === 0">
                            Programa aptitud, aspectos externos e internos en
                            ese orden, después del cierre de inscripción. El
                            inicio y el término controlan cuándo puede registrar
                            la evaluación el jurado.
                        </p>
                        <p class="muted" v-else>
                            Anuncia fechas de citación, publicaciones y trámites
                            posteriores. Los resultados se hacen visibles cuando
                            el gestor los publica.
                        </p>
                        <div
                            v-for="{ event, index } in group.entries"
                            :key="rowKeys.schedule[index]"
                            class="entry-card"
                        >
                            <div class="row between wrap">
                                <strong>{{
                                    event.stage
                                        ? reviewStages[event.stage]
                                        : "Aviso informativo"
                                }}</strong>
                                <button
                                    type="button"
                                    class="text-link"
                                    @click="removeRow('schedule', index)"
                                >
                                    Quitar
                                </button>
                            </div>
                            <label
                                >Actividad
                                <input
                                    v-model="event.label"
                                    maxlength="150"
                                    required
                                    placeholder="Ej. Clase modelo"
                            /></label>
                            <label v-if="!event.stage">
                                Tipo de aviso
                                <select v-model="event.purpose">
                                    <option :value="null">
                                        Actividad general
                                    </option>
                                    <option value="citacion">
                                        Citación de aspectos internos
                                    </option>
                                    <option value="reclamo">
                                        Canal de reclamos
                                    </option>
                                </select>
                            </label>
                            <div class="form-grid">
                                <label
                                    >Fecha y hora de inicio
                                    <input
                                        v-model="event.starts_at"
                                        type="datetime-local"
                                        required
                                /></label>
                                <label
                                    >Fecha y hora de término
                                    <small v-if="!event.stage">Opcional</small
                                    ><input
                                        v-model="event.ends_at"
                                        :required="Boolean(event.stage)"
                                        type="datetime-local"
                                        :min="event.starts_at || undefined"
                                /></label>
                            </div>
                            <label
                                >Indicaciones públicas
                                <small v-if="!event.purpose">Opcional</small
                                ><input
                                    v-model="event.detail"
                                    :required="Boolean(event.purpose)"
                                    maxlength="300"
                                    placeholder="Lugar, enlace o instrucciones"
                            /></label>
                        </div>
                        <div v-if="form.schedule.length < 20" class="row wrap">
                            <template v-if="groupIndex === 0">
                                <button
                                    v-for="[stage, title] in pendingStages"
                                    :key="stage"
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    @click="addScheduleEvent(title, stage)"
                                >
                                    <Icon name="Plus" :size="16" /> {{ title }}
                                </button>
                            </template>
                            <template v-else>
                                <select
                                    v-model="selectedNotice"
                                    aria-label="Modelo de aviso"
                                >
                                    <option value="">Otro aviso</option>
                                    <option
                                        v-for="notice in noticeTypes"
                                        :key="notice.label"
                                    >
                                        {{ notice.label }}
                                    </option>
                                </select>
                                <button
                                    type="button"
                                    class="btn btn-outline btn-sm"
                                    @click="addNotice"
                                >
                                    <Icon name="Plus" :size="16" /> Añadir aviso
                                </button>
                            </template>
                        </div>
                    </div>
                </section>
            </fieldset>
            <div class="form-wizard-nav">
                <button
                    type="button"
                    class="btn btn-outline"
                    :disabled="step === 1"
                    @click="prevStep"
                >
                    <Icon name="ArrowLeft" :size="16" /> Anterior
                </button>
                <div class="row wrap">
                    <EditorSaveActions
                        v-if="vacancy"
                        :editing="editingFicha"
                        :saved="true"
                        :dirty="form.isDirty"
                        :processing="form.processing"
                        edit-label="Editar ficha"
                        save-label="Guardar cambios de la ficha"
                        @edit="editingFicha = true"
                    />
                    <button
                        v-if="step < totalSteps"
                        type="button"
                        class="btn btn-primary"
                        @click="nextStep"
                    >
                        Siguiente <Icon name="ArrowRight" :size="16" />
                    </button>
                    <template v-else-if="!vacancy">
                        <label v-if="firstVacancy" class="check-label">
                            <input
                                v-model="form.is_demo"
                                type="checkbox"
                                :disabled="!$page.props.allowOfficial"
                            />
                            <span v-if="$page.props.allowOfficial">
                                Convocatoria de demostración
                            </span>
                            <span v-else>
                                Convocatoria de demostración (el modo oficial
                                requiere habilitación)
                            </span>
                        </label>
                        <button
                            class="btn btn-primary"
                            :disabled="form.processing"
                        >
                            <Icon name="Save" :size="17" />
                            {{
                                firstVacancy
                                    ? "Guardar plaza y crear convocatoria"
                                    : "Guardar ficha de plaza"
                            }}
                        </button>
                    </template>
                </div>
            </div>
        </form>

        <section id="documentos" class="panel">
            <div class="panel-heading">
                <Icon name="FileText" />
                <h2>5. Bases y documentos de consulta</h2>
            </div>
            <p v-if="!vacancy" class="muted">
                Guarda la ficha para adjuntar aquí las bases, anexos y
                comunicados en PDF.
            </p>
            <template v-else>
                <p class="muted">
                    Cada documento se adjunta a esta plaza. Se podrá abrir desde
                    el portal cuando se publique la convocatoria. Máximo diez
                    PDF, de hasta 5 MB cada uno.
                </p>
                <div
                    v-for="document in vacancy.public_documents"
                    :key="document.id"
                    class="schedule-row"
                >
                    <a
                        :href="url(document.path)"
                        target="_blank"
                        rel="noopener"
                        class="text-link"
                        >{{ document.name }}</a
                    >
                    <button
                        type="button"
                        class="btn btn-outline btn-sm"
                        @click="selectedDocument = document"
                    >
                        Retirar
                    </button>
                </div>
                <form
                    v-if="
                        vacancy.public_documents.length < 10 &&
                        showAttachmentForm
                    "
                    @submit.prevent="attach"
                >
                    <Errors :errors="attachment.errors" />
                    <div class="attachment-row">
                        <label
                            >Nombre visible
                            <input
                                ref="documentName"
                                v-model="attachment.name"
                                required
                                :disabled="attachment.processing"
                                maxlength="150"
                                placeholder="Ej. Bases de la plaza"
                        /></label>
                        <label
                            >Archivo PDF
                            <input
                                ref="fileInput"
                                type="file"
                                accept="application/pdf,.pdf"
                                required
                                :disabled="attachment.processing"
                                @change="
                                    attachment.file =
                                        $event.target.files[0] ?? null
                                "
                        /></label>
                        <button
                            type="submit"
                            class="btn btn-primary"
                            :disabled="
                                attachment.processing || !attachment.file
                            "
                        >
                            <Icon name="Upload" :size="17" />
                            {{
                                attachment.processing
                                    ? "Adjuntando…"
                                    : "Adjuntar documento"
                            }}
                        </button>
                    </div>
                    <button
                        v-if="addingDocument"
                        type="button"
                        class="text-link"
                        :disabled="attachment.processing"
                        @click="resetAttachment"
                    >
                        Cancelar
                    </button>
                </form>
                <div
                    v-if="
                        vacancy.public_documents.length > 0 &&
                        vacancy.public_documents.length < 10 &&
                        !showAttachmentForm
                    "
                    class="attachment-actions"
                >
                    <button
                        type="button"
                        class="btn btn-outline"
                        @click="addDocument"
                    >
                        <Icon name="Plus" :size="17" /> Agregar otros documentos
                    </button>
                </div>
            </template>
        </section>

        <form
            v-if="vacancy"
            class="panel"
            novalidate
            @submit.prevent="saveAptitude"
        >
            <h2 ref="aptitudeWizard" tabindex="-1" class="scroll-mt-6">
                Requisitos y documentos de postulación
            </h2>
            <nav
                aria-label="Pasos de configuración de la postulación"
                class="wizard-steps mt-4"
            >
                <button
                    v-for="(panel, index) in aptitudeSteps"
                    :key="panel.id"
                    type="button"
                    :class="{ active: aptitudeStep === index + 1 }"
                    :aria-current="
                        aptitudeStep === index + 1 ? 'step' : undefined
                    "
                    :aria-controls="panel.id"
                    @click="aptitudeStep = index + 1"
                >
                    <span aria-hidden="true">{{ index + 1 }}</span>
                    {{ panel.title }}
                </button>
            </nav>
            <Errors :errors="aptitude.errors" />
            <fieldset
                :disabled="!editingAptitude || aptitude.processing"
                :class="{
                    'saved-fields': requirementsSaved && !editingAptitude,
                }"
                class="m-0 min-w-0 border-0 p-0"
                aria-label="Configuración de requisitos y documentos"
            >
                <section
                    v-show="aptitudeStep === 1"
                    :id="aptitudeSteps[0].id"
                    class="form-section scroll-mt-6"
                    aria-labelledby="titulo-configuracion-perfil"
                >
                    <div class="panel-heading">
                        <Icon name="Users" />
                        <h3 id="titulo-configuracion-perfil" class="mb-0!">
                            1. Datos y perfil
                        </h3>
                    </div>
                    <ScreeningEditor
                        v-model="aptitude.screening_rules"
                        :uses-legacy-screening-scores="
                            usesLegacyScreeningScores
                        "
                    />
                </section>
                <section
                    v-for="step in documentSteps"
                    v-show="aptitudeStep === step.number"
                    :id="step.id"
                    :key="step.id"
                    :aria-labelledby="`${step.id}-titulo`"
                    class="form-section scroll-mt-6"
                >
                    <div class="panel-heading">
                        <Icon :name="step.icon" />
                        <h3 :id="`${step.id}-titulo`" class="mb-0!">
                            {{ step.number }}. {{ step.title }}
                        </h3>
                    </div>
                    <div v-if="step.syllabus" class="grid gap-3 sm:grid-cols-2">
                        <section
                            v-for="stage in [
                                { key: 'external', name: 'Aspectos externos' },
                                { key: 'internal', name: 'Aspectos internos' },
                            ]"
                            :key="stage.key"
                            class="entry-card"
                        >
                            <h4 class="font-semibold">{{ stage.name }}</h4>
                            <p class="muted">
                                {{
                                    stage.key === "external"
                                        ? "Credenciales del perfil y otros méritos, cada uno con su PDF. El sistema suma lo acreditado por la comisión."
                                        : "Configura los PDF de sílabo que se entregan con el expediente. Los jurados califican el sílabo, la clase modelo y la entrevista."
                                }}
                            </p>
                            <template v-if="folderBRubrics[stage.key]">
                                <p>
                                    Mínimo
                                    {{
                                        evaluationPoints.format(
                                            folderBRubrics[stage.key].minimum,
                                        )
                                    }}
                                    de
                                    {{
                                        evaluationPoints.format(
                                            folderBRubrics[stage.key].maximum,
                                        )
                                    }}
                                    puntos
                                </p>
                                <p
                                    v-if="!folderBRubrics[stage.key].saved"
                                    class="muted"
                                >
                                    Plantilla de la categoría pendiente de
                                    guardar.
                                </p>
                                <details class="mt-2">
                                    <summary>
                                        Ver
                                        {{
                                            folderBRubrics[stage.key].rubrics
                                                .length
                                        }}
                                        rubros
                                    </summary>
                                    <ol
                                        class="mt-2 list-decimal space-y-1 pl-5"
                                    >
                                        <li
                                            v-for="(
                                                name, index
                                            ) in folderBRubrics[stage.key]
                                                .rubrics"
                                            :key="index"
                                        >
                                            {{ name }}
                                        </li>
                                    </ol>
                                </details>
                                <Link
                                    v-if="canOpenRubrics"
                                    :href="
                                        url(folderBRubrics[stage.key].editUrl)
                                    "
                                    class="btn btn-outline btn-sm mt-3"
                                >
                                    {{
                                        folderBRubrics[stage.key].saved
                                            ? "Editar"
                                            : "Configurar"
                                    }}
                                    {{ stage.name.toLowerCase() }}
                                    <Icon name="ArrowRight" :size="15" />
                                </Link>
                            </template>
                            <p v-else class="muted">
                                Selecciona una categoría con una rúbrica
                                disponible.
                            </p>
                        </section>
                    </div>
                    <p v-if="step.syllabus && !canOpenRubrics" class="notice">
                        {{
                            hasEvaluation && form.category !== vacancy.category
                                ? "Al guardar la nueva categoría se reiniciarán las rúbricas con los mínimos que le corresponden."
                                : "Guarda los cambios pendientes antes de abrir las rúbricas."
                        }}
                    </p>
                    <p v-if="!step.syllabus" class="muted">
                        Define qué PDF debe adjuntar el postulante. Marca la
                        constancia de habilitación como obligatoria si la plaza
                        la exige. El jurado revisa cada documento por separado.
                    </p>
                    <div
                        v-if="!step.syllabus && editingAptitude"
                        class="row wrap mt-3"
                    >
                        <button
                            v-if="folderAGuide.length"
                            type="button"
                            class="btn btn-outline"
                            @click="loadFolderABase"
                        >
                            Cargar guía de nombramiento
                        </button>
                        <details
                            v-if="
                                aptitude.requirements.length < maxRequirements
                            "
                            class="w-fit"
                        >
                            <summary class="btn btn-outline">
                                Añadir otro documento
                            </summary>
                            <ul class="grid gap-2 mt-2">
                                <li>
                                    <button
                                        type="button"
                                        class="text-link"
                                        @click="addRequirement(null, $event)"
                                    >
                                        Documento personalizado
                                    </button>
                                </li>
                                <li
                                    v-for="preset in folderAPresets"
                                    :key="preset.key"
                                >
                                    <button
                                        type="button"
                                        class="text-link text-left"
                                        @click="addRequirement(preset, $event)"
                                    >
                                        {{ preset.label }}
                                    </button>
                                </li>
                            </ul>
                        </details>
                    </div>
                    <div
                        v-for="group in step.groups"
                        :key="group.title ?? step.id"
                        :class="{ 'mt-4': group.title }"
                    >
                        <h4 v-if="group.title" class="mb-2 font-semibold">
                            {{ group.title }}
                        </h4>
                        <div
                            v-for="{ item, index, guide } in group.entries"
                            :key="item.key"
                            class="entry-card"
                        >
                            <label>
                                <template v-if="guide">
                                    Documento {{ guide.number }} de la guía
                                </template>
                                <template v-else
                                    >Documento o declaración</template
                                >
                                <input
                                    v-model="item.label"
                                    :required="aptitudeStep === step.number"
                                    maxlength="1000"
                                />
                            </label>
                            <p v-if="guide" class="muted mt-2">
                                {{ guide.detail }}
                            </p>
                            <label class="check-label"
                                ><input
                                    v-model="item.required"
                                    type="checkbox"
                                    :disabled="item.key === bonusKey"
                                />
                                Obligatorio</label
                            >
                            <button
                                type="button"
                                class="text-link"
                                @click="aptitude.requirements.splice(index, 1)"
                            >
                                Quitar
                            </button>
                        </div>
                    </div>
                    <div
                        v-if="step.syllabus && editingAptitude"
                        class="row wrap mt-3"
                    >
                        <button
                            v-if="
                                aptitude.requirements.length <
                                    maxRequirements && !hasSyllabus
                            "
                            type="button"
                            class="btn btn-outline"
                            @click="addSyllabus"
                        >
                            Añadir sílabo general
                        </button>
                        <button
                            v-if="canLoadSyllabusCourses"
                            type="button"
                            class="btn btn-outline"
                            @click="
                                aptitude.requirements.push(...syllabusCourses)
                            "
                        >
                            Añadir sílabos por curso
                        </button>
                    </div>
                </section>
            </fieldset>
            <div class="form-wizard-nav">
                <button
                    type="button"
                    class="btn btn-outline"
                    :disabled="aptitudeStep === 1"
                    @click="navigateAptitudeStep(aptitudeStep - 1)"
                >
                    <Icon name="ArrowLeft" :size="16" /> Anterior
                </button>
                <div class="row wrap">
                    <EditorSaveActions
                        :editing="editingAptitude"
                        :saved="requirementsSaved"
                        :dirty="aptitude.isDirty"
                        :processing="aptitude.processing"
                        edit-label="Editar requisitos"
                        save-label="Guardar requisitos y documentos"
                        @edit="editingAptitude = true"
                    />
                    <button
                        v-if="aptitudeStep < aptitudeSteps.length"
                        type="button"
                        class="btn btn-primary"
                        @click="navigateAptitudeStep(aptitudeStep + 1)"
                    >
                        Siguiente <Icon name="ArrowRight" :size="16" />
                    </button>
                </div>
            </div>
        </form>

        <div
            v-if="selectedDocument"
            class="modal-backdrop"
            @click.self="selectedDocument = null"
        >
            <section
                class="modal"
                role="dialog"
                aria-modal="true"
                aria-labelledby="retirar-pdf"
            >
                <h2 id="retirar-pdf">Retirar PDF de la plaza</h2>
                <p>{{ selectedDocument.name }}</p>
                <div class="row end">
                    <button
                        type="button"
                        class="btn btn-outline"
                        :disabled="removing.processing"
                        @click="selectedDocument = null"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        class="btn btn-primary"
                        :disabled="removing.processing"
                        @click="removeDocument"
                    >
                        Retirar documento
                    </button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.saved-fields :deep(input:disabled),
.saved-fields :deep(select:disabled),
.saved-fields :deep(textarea:disabled) {
    background-color: #edf3f8 !important;
    color: #36536a !important;
}

.attachment-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
    align-items: end;
    gap: 16px;
}

.attachment-row > label {
    margin-bottom: 0;
}

.attachment-row input[type="file"] {
    display: block;
    min-width: 0;
    width: 100%;
    padding: 8px;
    border: 1px solid var(--border, #d5e0eb);
    border-radius: 7px;
}

.attachment-actions {
    margin-top: 16px;
}

@media (max-width: 760px) {
    .attachment-row {
        grid-template-columns: minmax(0, 1fr);
    }

    .attachment-row > button {
        justify-self: start;
    }
}
</style>
