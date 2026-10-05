<script setup>
// A native select styled with the design tokens: the app shares no select
// component with plugins, and a native element keeps full keyboard support.
defineProps({
    modelValue: { type: [String, Number, null], default: '' },
    options: { type: Array, required: true }, // [{ value, label }]
    id: { type: String, default: undefined },
    disabled: { type: Boolean, default: false },
    invalid: { type: Boolean, default: false },
});

defineEmits(['update:modelValue']);
</script>

<template>
    <select
        :id="id"
        class="csv-import-export-select"
        :class="{ 'is-invalid': invalid }"
        :value="modelValue ?? ''"
        :disabled="disabled"
        @change="$emit('update:modelValue', $event.target.value)"
    >
        <option v-for="option in options" :key="String(option.value)" :value="option.value">
            {{ option.label }}
        </option>
    </select>
</template>

<style scoped>
.csv-import-export-select {
    width: 100%;
    height: 2.25rem;
    padding: 0 2rem 0 0.75rem;
    border-radius: 0.375rem;
    border: 1px solid hsl(var(--border-subtle));
    background-color: hsl(var(--surface-raised));
    color: hsl(var(--text-primary));
    font-size: 0.875rem;
}
.csv-import-export-select:focus {
    outline: 2px solid hsl(var(--ring));
    outline-offset: 1px;
}
.csv-import-export-select.is-invalid {
    border-color: hsl(var(--status-danger));
}
.csv-import-export-select:disabled {
    opacity: 0.6;
}
</style>
