<script setup>
import { computed } from 'vue';
import { t } from '../i18n.js';
import { ui } from '../sdk.js';

const props = defineProps({
    status: { type: String, required: true },
});

const variant = computed(() => ({
    uploaded: 'neutral',
    validating: 'info',
    validated: 'brand',
    queued: 'info',
    importing: 'info',
    exporting: 'info',
    completed: 'success',
    failed: 'danger',
}[props.status] ?? 'neutral'));
</script>

<template>
    <component :is="ui.Badge" :variant="variant" size="sm" :dot="['validating', 'queued', 'importing', 'exporting'].includes(status)">
        {{ t(`status.${status}`) }}
    </component>
</template>
