<script setup>
import Icon from "./Icon.vue";

defineProps({
    editing: Boolean,
    saved: Boolean,
    dirty: Boolean,
    processing: Boolean,
    editLabel: String,
    saveLabel: String,
});
defineEmits(["edit"]);
</script>

<template>
    <div class="flex flex-wrap items-center gap-2">
        <span
            role="status"
            class="badge"
            :class="{ 'badge-apto': saved && !editing }"
        >
            {{
                processing
                    ? "Guardando…"
                    : editing
                      ? dirty
                          ? "Cambios sin guardar"
                          : "En edición"
                      : saved
                        ? "Guardado"
                        : "Sin configurar"
            }}
        </span>
        <button
            type="button"
            class="btn btn-outline"
            :disabled="editing || processing"
            @click="$emit('edit')"
        >
            <Icon name="Settings2" :size="16" /> {{ editLabel }}
        </button>
        <button
            type="submit"
            class="btn btn-primary"
            :disabled="!editing || processing"
        >
            <Icon name="Save" :size="17" /> {{ saveLabel }}
        </button>
    </div>
</template>
