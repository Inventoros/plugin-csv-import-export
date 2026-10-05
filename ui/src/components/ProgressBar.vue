<script setup>
defineProps({
    value: { type: Number, required: true },
    label: { type: String, default: '' },
});
</script>

<template>
    <div class="csv-import-export-progress">
        <div
            class="track"
            role="progressbar"
            :aria-valuenow="value"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="label"
        >
            <div class="bar" :style="{ width: `${Math.max(0, Math.min(100, value))}%` }" />
        </div>
        <span v-if="label" class="label">{{ label }}</span>
    </div>
</template>

<style scoped>
.csv-import-export-progress {
    display: flex;
    flex-direction: column;
    gap: 0.375rem;
}
.track {
    height: 0.5rem;
    border-radius: 9999px;
    background: hsl(var(--surface-sunken));
    overflow: hidden;
}
.bar {
    height: 100%;
    border-radius: 9999px;
    background: hsl(var(--accent));
    transition: width 0.3s ease;
}
.label {
    font-size: 0.75rem;
    color: hsl(var(--text-secondary));
}
</style>
