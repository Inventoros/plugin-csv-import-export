<script setup>
// One import or export: column mapping, dry-run results, import progress
// and results, or the export download.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '../i18n.js';
import { AppLayout, Head, router, ui, useForm, formatDate, formatNumber } from '../sdk.js';
import SelectInput from '../components/SelectInput.vue';
import StatusBadge from '../components/StatusBadge.vue';
import ProgressBar from '../components/ProgressBar.vue';

const props = defineProps({
    title: { type: String, default: '' },
    run: { type: Object, required: true },
    entity: { type: Object, required: true },
    preview: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    errors: { type: Array, default: () => [] },
    can: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const { PageHeader, Card, Button, StatTile } = ui;

const isImport = computed(() => props.run.direction === 'import');
const entityName = computed(() => t(`entities.${props.run.entity}`));
const heading = computed(() => (isImport.value
    ? t('run.importTitle', { entity: entityName.value })
    : t('run.exportTitle', { entity: entityName.value })));

// ---------- Mapping ----------

const initialMapping = () => {
    const mapping = {};
    props.entity.fields.forEach((field) => {
        const index = props.run.mapping?.[field.name];
        mapping[field.name] = index === undefined || index === null ? '' : String(index);
    });

    return mapping;
};

const initialOptions = () => {
    const options = {};
    Object.entries(props.entity.options).forEach(([name, values]) => {
        options[name] = props.run.options?.[name] ?? values[0];
    });

    return options;
};

const form = useForm({
    mapping: initialMapping(),
    options: initialOptions(),
    template_name: '',
});

const saveAsTemplate = ref(false);
const chosenTemplate = ref('');

const columnOptions = computed(() => [
    { value: '', label: t('map.notImported') },
    ...props.run.headers.map((header, index) => ({ value: String(index), label: header || `#${index + 1}` })),
]);

const example = (fieldName) => {
    const index = form.mapping[fieldName];
    if (index === '' || index === undefined) {
        return '';
    }

    const values = props.preview
        .map((row) => row[Number(index)])
        .filter((value) => value !== undefined && value !== null && String(value).trim() !== '');

    return values.slice(0, 2).join(', ');
};

const applyTemplate = () => {
    const template = props.templates.find((item) => String(item.id) === chosenTemplate.value);
    if (!template) {
        return;
    }

    props.entity.fields.forEach((field) => {
        const index = template.mapping?.[field.name];
        form.mapping[field.name] = index === undefined || index === null ? '' : String(index);
    });
    Object.keys(form.options).forEach((name) => {
        if (template.options?.[name]) {
            form.options[name] = template.options[name];
        }
    });
};

const templateOptions = computed(() => [
    { value: '', label: t('map.chooseTemplate') },
    ...props.templates.map((template) => ({ value: String(template.id), label: template.name })),
]);

const rulesText = computed(() => props.entity.rules
    .map((group) => group.map((name) => t(`fields.${name}`)).join(' / '))
    .join(', '));

const check = () => {
    form.transform((data) => ({
        ...data,
        template_name: saveAsTemplate.value ? data.template_name : '',
    })).post(props.urls.check, { preserveScroll: true });
};

// ---------- Commit / discard ----------

const committing = ref(false);
const validRows = computed(() => Math.max(0, props.run.totalRows - props.run.counts.errors));

const commit = () => {
    if (props.run.counts.errors > 0
        && !window.confirm(t('results.commitConfirm', { errors: formatNumber(props.run.counts.errors) }))) {
        return;
    }

    committing.value = true;
    router.post(props.urls.commit, {}, {
        preserveScroll: true,
        onFinish: () => {
            committing.value = false;
        },
    });
};

const discard = () => {
    if (window.confirm(t('run.discardConfirm'))) {
        router.delete(props.urls.discard);
    }
};

// ---------- Live progress ----------

let timer = null;
const poll = () => {
    if (props.run.active && document.visibilityState === 'visible') {
        router.reload({ only: ['run', 'errors', 'can', 'preview'] });
    }
};

onMounted(() => {
    timer = window.setInterval(poll, 2000);
});
onBeforeUnmount(() => window.clearInterval(timer));

// When a check finishes, show the saved mapping.
watch(() => props.run.status, () => {
    Object.assign(form.mapping, initialMapping());
    Object.assign(form.options, initialOptions());
});

const showMapping = computed(() => isImport.value && props.can.check && !props.run.active);
const showDryRun = computed(() => isImport.value && props.run.status === 'validated');
const showImportResults = computed(() => isImport.value && ['queued', 'importing', 'completed'].includes(props.run.status)
    || (isImport.value && props.run.status === 'failed' && props.run.committedRows > 0));

const progressLabel = computed(() => t('run.progress', {
    done: formatNumber(props.run.doneRows),
    total: formatNumber(props.run.totalRows),
}));

const hasMoreErrors = computed(() => props.errors.length >= 100);
</script>

<template>
    <Head :title="heading" />
    <AppLayout>
        <div class="csv-import-export">
            <PageHeader :eyebrow="t('run.eyebrow', { id: run.id })" :title="heading">
                <template #actions>
                    <Button as="Link" :href="urls.index" variant="secondary" size="sm">{{ t('nav.back') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <div class="meta">
                    <span><StatusBadge :status="run.status" /></span>
                    <span v-if="run.fileName">{{ t('run.file') }}: <strong>{{ run.fileName }}</strong></span>
                    <span v-else>{{ run.format.toUpperCase() }}</span>
                    <span v-if="run.user">{{ t('run.startedBy') }}: <strong>{{ run.user }}</strong></span>
                    <span>{{ formatDate(run.createdAt) }}</span>
                </div>

                <div v-if="run.active" style="margin-top: 1rem">
                    <ProgressBar :value="run.progress" :label="run.totalRows > 0 ? progressLabel : t('run.working')" />
                </div>

                <p v-if="run.status === 'failed' && run.message" class="alert" style="margin-top: 1rem" role="alert">
                    {{ t('run.failed') }} {{ run.message }}
                </p>

                <div v-if="!isImport && run.status === 'completed'" class="actions" style="margin-top: 1rem">
                    <Button v-if="can.download" as="a" :href="urls.download">{{ t('run.download') }}</Button>
                    <span class="help">{{ t('run.rowsExported', { count: formatNumber(run.totalRows) }) }}</span>
                </div>
                <p v-if="!isImport && run.status === 'completed' && !can.download" class="help" style="margin-top: 0.5rem">
                    {{ t('run.noAccessToFile') }}
                </p>
            </Card>

            <!-- Dry-run results -->
            <Card v-if="showDryRun">
                <h2 class="section-title">{{ t('results.dryRunTitle') }}</h2>
                <p class="section-help">{{ t('results.dryRunHelp') }}</p>
                <div class="stats" style="margin-top: 1rem">
                    <StatTile :label="t('results.rows')" :value="formatNumber(run.totalRows)" />
                    <StatTile :label="t('results.create')" :value="formatNumber(run.counts.created)" />
                    <StatTile :label="t('results.update')" :value="formatNumber(run.counts.updated)" />
                    <StatTile :label="t('results.unchanged')" :value="formatNumber(run.counts.unchanged)" />
                    <StatTile :label="t('results.errors')" :value="formatNumber(run.counts.errors)" />
                </div>
                <div class="actions" style="margin-top: 1rem">
                    <Button v-if="can.commit && validRows > 0" :disabled="committing" :loading="committing" @click="commit">
                        {{ committing
                            ? t('results.committing')
                            : run.counts.errors > 0
                                ? t('results.commitSkipping', { count: formatNumber(validRows), errors: formatNumber(run.counts.errors) })
                                : t('results.commit', { count: formatNumber(validRows) }) }}
                    </Button>
                    <span v-else class="help">{{ t('results.nothing') }}</span>
                </div>
            </Card>

            <!-- Import results -->
            <Card v-if="showImportResults">
                <h2 class="section-title">{{ t('results.importTitle') }}</h2>
                <div class="stats" style="margin-top: 1rem">
                    <StatTile :label="t('results.created')" :value="formatNumber(run.counts.created)" />
                    <StatTile :label="t('results.updated')" :value="formatNumber(run.counts.updated)" />
                    <StatTile :label="t('results.unchanged')" :value="formatNumber(run.counts.unchanged)" />
                    <StatTile v-if="run.entity === 'stock_levels'" :label="t('results.held')" :value="formatNumber(run.counts.held)" />
                    <StatTile :label="t('results.errors')" :value="formatNumber(run.counts.errors)" />
                </div>
                <p v-if="run.counts.held > 0" class="help" style="margin-top: 0.75rem">{{ t('results.heldHelp') }}</p>
            </Card>

            <!-- Row errors -->
            <Card v-if="isImport && errors.length > 0">
                <div class="actions" style="justify-content: space-between">
                    <h2 class="section-title">{{ t('errors.title') }}</h2>
                    <Button as="a" :href="urls.errors" variant="secondary" size="sm">{{ t('errors.download') }}</Button>
                </div>
                <p v-if="hasMoreErrors" class="help">{{ t('errors.more', { count: errors.length }) }}</p>
                <div class="table-wrap" style="margin-top: 0.75rem">
                    <table class="plain">
                        <thead>
                            <tr>
                                <th scope="col">{{ t('errors.line') }}</th>
                                <th scope="col">{{ t('errors.field') }}</th>
                                <th scope="col">{{ t('errors.problem') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(error, index) in errors" :key="index">
                                <td class="mono">{{ error.line }}</td>
                                <td>{{ error.field ? t(`fields.${error.field}`) : '' }}</td>
                                <td>{{ error.message }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <!-- Mapping -->
            <Card v-if="showMapping">
                <h2 class="section-title">{{ t('map.title') }}</h2>
                <p class="section-help">{{ t('map.help') }}</p>
                <p class="section-help" style="margin-top: 0.25rem">{{ t('map.rulesHelp', { rules: rulesText }) }}</p>

                <form class="form" @submit.prevent="check">
                    <div v-if="templates.length > 0" class="actions">
                        <label class="label" for="cie-apply-template">{{ t('map.applyTemplate') }}</label>
                        <div style="min-width: 14rem">
                            <SelectInput id="cie-apply-template" v-model="chosenTemplate" :options="templateOptions" @update:model-value="applyTemplate" />
                        </div>
                    </div>

                    <div class="table-wrap">
                        <table class="plain">
                            <thead>
                                <tr>
                                    <th scope="col">{{ t('map.field') }}</th>
                                    <th scope="col">{{ t('map.column') }}</th>
                                    <th scope="col">{{ t('map.example') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="field in entity.fields" :key="field.name">
                                    <td>
                                        <label :for="`cie-map-${field.name}`">{{ t(`fields.${field.name}`) }}</label>
                                        <span v-if="field.required" class="required" :title="t('map.required')">*</span>
                                    </td>
                                    <td style="min-width: 14rem">
                                        <SelectInput :id="`cie-map-${field.name}`" v-model="form.mapping[field.name]" :options="columnOptions" />
                                    </td>
                                    <td class="muted">{{ example(field.name) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="form.errors.mapping" class="error" role="alert">{{ form.errors.mapping }}</p>

                    <div v-for="(values, name) in entity.options" :key="name" class="field">
                        <label class="label" :for="`cie-option-${name}`">{{ t(`options.${name}`) }}</label>
                        <SelectInput
                            :id="`cie-option-${name}`"
                            v-model="form.options[name]"
                            :options="values.map((value) => ({ value, label: t(`options.${value}`) }))"
                        />
                    </div>

                    <div v-if="can.saveTemplate" class="field">
                        <label class="check-row">
                            <input v-model="saveAsTemplate" type="checkbox" />
                            <span class="label">{{ t('map.saveTemplate') }}</span>
                        </label>
                        <div v-if="saveAsTemplate" class="field">
                            <label class="label" for="cie-template-name">{{ t('map.templateName') }}</label>
                            <input id="cie-template-name" v-model="form.template_name" class="text-input" maxlength="120" />
                            <p v-if="form.errors.template_name" class="error">{{ form.errors.template_name }}</p>
                        </div>
                    </div>

                    <div class="actions">
                        <Button type="submit" :disabled="form.processing" :loading="form.processing">
                            {{ form.processing ? t('map.checking') : run.status === 'validated' ? t('map.recheck') : t('map.check') }}
                        </Button>
                        <Button v-if="can.discard" variant="ghost" @click="discard">{{ t('run.discard') }}</Button>
                    </div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>
