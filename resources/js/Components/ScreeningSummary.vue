<script setup>
import Icon from "./Icon.vue";
defineProps({
    report: Object,
    verified: Boolean,
});
function checkLabel(label) {
    return label.startsWith("Grado académico mínimo:")
        ? label.replace(/\(acredita Doctor · [\d.,]+ pts\)$/, "(Doctorado)")
        : label;
}
</script>
<template>
    <section v-if="report?.enabled" class="screening-summary">
        <div class="row between wrap">
            <h3>
                {{
                    verified
                        ? "Cálculo con sustentos verificados"
                        : "Comprobación automática de lo declarado"
                }}
            </h3>
            <span
                class="badge"
                :class="report.eligible ? 'badge-apto' : 'badge-no_apto'"
                >{{
                    report.eligible
                        ? verified
                            ? "Mínimos acreditados"
                            : "Mínimos declarados completos"
                        : "Faltan requisitos mínimos"
                }}</span
            >
        </div>
        <p class="footnote">
            Corte: {{ report.cutoff }}.
            <template v-if="verified">
                El cálculo usa la documentación aceptada en la revisión.
            </template>
            <template v-else>
                La comisión determina la aptitud al revisar el expediente.
            </template>
        </p>
        <div
            class="screening-check"
            v-for="(check, i) in report.checks"
            :key="i"
        >
            <Icon
                :name="check.passed ? 'CheckCircle2' : 'CircleAlert'"
                :size="17"
            /><span>{{ checkLabel(check.label) }}</span
            ><b>{{ check.passed ? "Cumple" : "Pendiente" }}</b>
        </div>
        <div class="screening-metrics">
            <div>
                <small>Experiencia sin duplicar</small
                ><b>{{ report.experience_days }} días</b
                ><small>{{ report.complete_years }} años completos</small>
            </div>
            <div>
                <small>{{
                    verified
                        ? "Capacitación acreditada"
                        : "Capacitación declarada"
                }}</small
                ><b>{{ report.training_hours }} horas</b>
            </div>
        </div>
    </section>
</template>
