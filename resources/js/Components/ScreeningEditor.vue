<script setup>
import { computed, reactive } from "vue";
import { screeningRecordId } from "../lib/screening";

defineProps({ usesLegacyScreeningScores: Boolean });
const model = defineModel({ required: true });
const optionText = reactive(new Map());
const pointLabels = computed(() => ({
    titulo: "Puntos por título profesional",
    ...(model.value.academic_credentials
        ? { bachiller: "Puntos por bachiller" }
        : {}),
    maestro: "Puntos por maestro",
    doctor: "Puntos por doctor",
    ...(model.value.academic_credentials && model.value.allow_residency
        ? { segunda_especialidad: "Puntos por segunda especialidad admitida" }
        : {}),
}));
function addRequirement() {
    model.value.fields.push({
        key: screeningRecordId().replaceAll("-", "").slice(0, 30),
        label: "",
        type: "text",
        required: true,
        options: [],
        expected_value: "",
        requires_document: true,
    });
}
function updateOptions(field, value) {
    optionText.set(field.key, value);
    field.options = value
        .split(",")
        .map((option) => option.trim())
        .filter(Boolean);
}
function removeRequirement(index) {
    optionText.delete(model.value.fields[index].key);
    model.value.fields.splice(index, 1);
}
</script>
<template>
    <div class="screening-editor">
        <label class="check-label">
            <input
                type="checkbox"
                v-model="model.enabled"
                aria-describedby="screening-purpose"
            />
            Comprobar requisitos mínimos durante la postulación
        </label>
        <p id="screening-purpose" class="muted">
            El sistema comprueba los mínimos declarados antes de que el
            postulante avance al Fólder A.
        </p>
        <template v-if="model.enabled">
            <section class="form-section">
                <h4 class="mb-3 font-semibold">Formación profesional</h4>
                <div class="form-grid">
                    <label>
                        Título profesional solicitado
                        <small
                            >Al activar la comprobación, se pide un título
                            profesional.</small
                        >
                        <input
                            v-model="model.professional_title_requirement"
                            maxlength="250"
                            placeholder="Ej. Ingeniero de Sistemas o afín"
                        />
                    </label>
                    <label>
                        Grado académico mínimo
                        <select v-model="model.minimum_degree">
                            <option value="titulo">Título profesional</option>
                            <option value="maestro">Maestro / Magíster</option>
                            <option value="doctor">Doctor</option>
                        </select>
                    </label>
                    <label>
                        Especialidad solicitada (si aplica)
                        <small
                            >El postulante declara la suya y el jurado la
                            verifica.</small
                        >
                        <input
                            v-model="model.specialty_requirement"
                            maxlength="250"
                            placeholder="Ej. Seguridad informática"
                        />
                    </label>
                </div>
                <label class="check-label">
                    <input
                        type="checkbox"
                        v-model="model.academic_credentials"
                    />
                    Registrar grados y títulos por separado
                </label>
            </section>
            <section class="form-section">
                <h4 class="mb-3 font-semibold">
                    Experiencia profesional y docente
                </h4>
                <div class="form-grid">
                    <label>
                        Experiencia mínima (meses)
                        <small
                            >{{
                                (
                                    Number(
                                        model.minimum_experience_months || 0,
                                    ) / 12
                                ).toFixed(1)
                            }}
                            años</small
                        ><input
                            v-model.number="model.minimum_experience_months"
                            type="number"
                            min="0"
                            max="600"
                            required /></label
                    ><label
                        >Experiencia que se computa<select
                            v-model="model.experience_type"
                        >
                            <option value="toda">Profesional y docente</option>
                            <option value="profesional">
                                Solo profesional
                            </option>
                            <option value="docente">Solo docente</option>
                        </select></label
                    >
                </div>
                <label class="check-label">
                    <input
                        type="checkbox"
                        v-model="model.count_from_bachelor"
                    />
                    Contar la experiencia desde la obtención del bachiller
                </label>
            </section>
            <section class="form-section">
                <h4 class="mb-3 font-semibold">Capacitaciones</h4>
                <div class="form-grid">
                    <label>
                        Capacitación mínima (horas)
                        <small>Usa 0 si la plaza no exige un mínimo.</small>
                        <input
                            v-model.number="model.minimum_training_hours"
                            type="number"
                            min="0"
                            max="10000"
                            required
                        />
                    </label>
                </div>
            </section>
            <details
                v-if="usesLegacyScreeningScores"
                class="form-section"
                @invalid.capture="$event.currentTarget.open = true"
            >
                <summary>Puntaje del formulario anterior</summary>
                <div class="form-grid">
                    <label v-for="(title, key) in pointLabels" :key="key"
                        >{{ title
                        }}<input
                            v-model.number="model.degree_points[key]"
                            type="number"
                            step="0.001"
                            min="0"
                            max="100"
                            required /></label
                    ><label
                        >Puntos por año completo<input
                            v-model.number="model.experience_points_per_year"
                            type="number"
                            step="0.001"
                            min="0"
                            max="100"
                            required /></label
                    ><label
                        >Tope de puntos por experiencia<input
                            v-model.number="model.experience_cap"
                            type="number"
                            step="0.001"
                            min="0"
                            max="100"
                            required /></label
                    ><label
                        >Horas de capacitación por punto<input
                            v-model.number="model.training_hours_per_point"
                            type="number"
                            min="1"
                            max="5000"
                            required /></label
                    ><label
                        >Tope de puntos por capacitación<input
                            v-model.number="model.training_cap"
                            type="number"
                            step="0.001"
                            min="0"
                            max="100"
                            required
                    /></label>
                </div>
                <p v-if="model.academic_credentials" class="footnote">
                    Se puntúa un título profesional y el grado de mayor puntaje,
                    hasta 10 puntos. Se suman periodos sin superposición y horas
                    de los cursos declarados.
                </p>
                <p v-else class="footnote">
                    Puntúa solo el grado seleccionado. Se suman periodos sin
                    superposición y horas de los cursos declarados.
                </p>
            </details>
            <section class="form-section">
                <h4 class="mb-3 font-semibold">
                    Colegiatura y habilitación profesional
                </h4>
                <label class="check-label">
                    <input
                        type="checkbox"
                        v-model="model.require_professional_license"
                    />
                    Exigir habilitación profesional vigente
                </label>
                <p v-if="model.require_professional_license" class="muted mt-2">
                    El postulante confirma su habilitación y adjunta la
                    constancia en este paso. El jurado verifica el PDF al
                    revisar el expediente.
                </p>
            </section>
            <section class="form-section">
                <details
                    class="custom-field-editor"
                    :open="model.fields.length > 0"
                    @invalid.capture="$event.currentTarget.open = true"
                >
                    <summary>Configurar requisitos adicionales</summary>
                    <p class="muted">
                        El postulante los completa en Datos y perfil. Puedes
                        exigir una respuesta y pedir su constancia en el Fólder
                        A.
                    </p>
                    <div
                        v-for="(f, i) in model.fields"
                        :key="f.key"
                        class="custom-field-editor"
                    >
                        <div class="form-grid">
                            <label
                                >Requisito<input
                                    v-model="f.label"
                                    required
                                    maxlength="200"
                                    placeholder="Ej. Certificación de quechua" /></label
                            ><label
                                >Tipo de respuesta<select v-model="f.type">
                                    <option value="text">Texto</option>
                                    <option value="select">Selección</option>
                                    <option value="number">Número</option>
                                    <option value="date">Fecha</option>
                                </select></label
                            ><label v-if="f.type === 'select'"
                                >Opciones separadas por coma<input
                                    :value="
                                        optionText.get(f.key) ??
                                        f.options.join(', ')
                                    "
                                    @input="
                                        updateOptions(f, $event.target.value)
                                    "
                                    required
                                    placeholder="Básico, Intermedio, Avanzado" /></label
                            ><label
                                >Respuesta exigida (opcional)<input
                                    v-model="f.expected_value"
                                    maxlength="100"
                                    placeholder="Déjala en blanco para aceptar cualquier respuesta"
                            /></label>
                        </div>
                        <div class="row wrap">
                            <label class="check-label"
                                ><input
                                    v-model="f.required"
                                    type="checkbox"
                                />Obligatorio</label
                            ><label class="check-label"
                                ><input
                                    v-model="f.requires_document"
                                    type="checkbox"
                                />Pedir sustento PDF</label
                            ><button
                                type="button"
                                class="text-link"
                                @click="removeRequirement(i)"
                            >
                                Quitar requisito
                            </button>
                        </div>
                    </div>
                    <div class="row wrap">
                        <button
                            type="button"
                            class="btn btn-outline btn-sm"
                            @click="addRequirement"
                        >
                            Añadir requisito adicional
                        </button>
                    </div>
                </details>
            </section>
        </template>
    </div>
</template>
