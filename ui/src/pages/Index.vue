<script setup>
// Start page: import a file, start an export, and the run history.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { t } from '../i18n.js';
import { AppLayout, Head, Link, router, ui, useForm, fill, formatDate, formatNumber } from '../sdk.js';
import SelectInput from '../components/SelectInput.vue';
import StatusBadge from '../components/StatusBadge.vue';

const props = defineProps({
    title: { type: String, default: 'CSV Import/Export' },
    entities: { type: Array, required: true },
    formats: { type: Array, required: true },
    runs: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    limits: { type: Object, required: true },
    can: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const { PageHeader, Card, Button, Badge, DataTable } = ui;

const importable = computed(() => props.entities.filter((entity) => entity.canImport));
const exportable = computed(() => props.entities.filter((entity) => entity.canExport));

const entityOptions = (list) => list.map((entity) => ({ value: entity.key, label: t(`entities.${entity.key}`) }));

const upload = useForm({
    entity: importable.value[0]?.key ?? '',
    template_id: '',
    file: null,
});

const templateOptions = computed(() => [
    { value: '', label: t('import.noTemplate') },
    ...props.templates
        .filter((template) => template.entity === upload.entity)
        .map((template) => ({ value: String(template.id), label: template.name })),
]);

watch(() => upload.entity, () => {
    upload.template_id = '';
});

const fileInput = ref(null);
const onFile = (event) => {
    upload.file = event.target.files?.[0] ?? null;
};

const submitUpload = () => {
    upload.post(props.urls.upload, { forceFormData: true, preserveScroll: true });
};

const exportForm = useForm({
    entity: exportable.value[0]?.key ?? '',
    format: props.formats[0] ?? 'csv',
});

const submitExport = () => exportForm.post(props.urls.export, { preserveScroll: true });

const sampleUrl = computed(() => (upload.entity ? fill(props.urls.sample, '__entity__', upload.entity) : null));

const columns = computed(() => [
    { key: 'type', label: t('history.type') },
    { key: 'entity', label: t('history.entity') },
    { key: 'file', label: t('history.file') },
    { key: 'status', label: t('history.status') },
    { key: 'rows', label: t('history.rows'), align: 'right' },
    { key: 'by', label: t('history.by') },
    { key: 'when', label: t('history.when') },
]);

const rows = computed(() => props.runs.map((run) => ({ ...run, href: fill(props.urls.run, '__run__', run.id) })));

const open = (row) => router.visit(row.href);

// Keep the history fresh while something is running.
let timer = null;
const anyActive = computed(() => props.runs.some((run) => run.active));
const poll = () => {
    if (anyActive.value && document.visibilityState === 'visible') {
        router.reload({ only: ['runs'] });
    }
};

onMounted(() => {
    timer = window.setInterval(poll, 3000);
});
onBeforeUnmount(() => window.clearInterval(timer));
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <div class="csv-import-export">
            <PageHeader :title="t('title')" :description="t('description')">
                <template #actions>
                    <Button v-if="can.manageTemplates && urls.templates" as="Link" :href="urls.templates" variant="secondary" size="sm">
                        {{ t('nav.templates') }}
                    </Button>
                    <Button v-if="can.scheduleExports && urls.schedules" as="Link" :href="urls.schedules" variant="secondary" size="sm">
                        {{ t('nav.schedules') }}
                    </Button>
                </template>
            </PageHeader>

            <div v-if="urls.coreImportExport" class="note">
                <span>{{ t('coreNote') }}</span>
                <Link :href="urls.coreImportExport" class="link">{{ t('coreLink') }}</Link>
            </div>

            <div class="grid-2">
                <Card v-if="can.import">
                    <h2 class="section-title">{{ t('import.title') }}</h2>
                    <p class="section-help">{{ t('import.help', { mb: limits.maxMegabytes, rows: formatNumber(limits.maxRows) }) }}</p>

                    <p v-if="importable.length === 0" class="help" style="margin-top: 1rem">{{ t('import.none') }}</p>

                    <form v-else class="form" @submit.prevent="submitUpload">
                        <div class="field">
                            <label class="label" for="cie-import-entity">{{ t('import.entity') }}</label>
                            <SelectInput id="cie-import-entity" v-model="upload.entity" :options="entityOptions(importable)" />
                            <p class="help">{{ t(`entityHelp.${upload.entity}`) }}</p>
                            <p v-if="upload.errors.entity" class="error">{{ upload.errors.entity }}</p>
                        </div>

                        <div v-if="templateOptions.length > 1" class="field">
                            <label class="label" for="cie-import-template">{{ t('import.template') }}</label>
                            <SelectInput id="cie-import-template" v-model="upload.template_id" :options="templateOptions" />
                        </div>

                        <div class="field">
                            <label class="label" for="cie-import-file">{{ t('import.file') }}</label>
                            <input
                                id="cie-import-file"
                                ref="fileInput"
                                class="file-input"
                                type="file"
                                accept=".csv,.tsv,.txt,.xlsx,text/csv,text/tab-separated-values,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                @change="onFile"
                            />
                            <p v-if="upload.errors.file" class="error">{{ upload.errors.file }}</p>
                        </div>

                        <div class="actions">
                            <Button type="submit" :disabled="upload.processing || !upload.file || !upload.entity" :loading="upload.processing">
                                {{ upload.processing ? t('import.uploading') : t('import.upload') }}
                            </Button>
                            <a v-if="sampleUrl" :href="sampleUrl" class="link">{{ t('import.sample') }}</a>
                        </div>
                    </form>
                </Card>

                <Card v-if="can.export">
                    <h2 class="section-title">{{ t('export.title') }}</h2>
                    <p class="section-help">{{ t('export.help') }}</p>

                    <p v-if="exportable.length === 0" class="help" style="margin-top: 1rem">{{ t('export.none') }}</p>

                    <form v-else class="form" @submit.prevent="submitExport">
                        <div class="field">
                            <label class="label" for="cie-export-entity">{{ t('export.entity') }}</label>
                            <SelectInput id="cie-export-entity" v-model="exportForm.entity" :options="entityOptions(exportable)" />
                            <p v-if="exportForm.errors.entity" class="error">{{ exportForm.errors.entity }}</p>
                        </div>

                        <fieldset class="field">
                            <legend class="label">{{ t('export.format') }}</legend>
                            <div class="radio-row">
                                <label v-for="format in formats" :key="format">
                                    <input v-model="exportForm.format" type="radio" name="cie-export-format" :value="format" />
                                    <span>{{ format.toUpperCase() }}</span>
                                </label>
                            </div>
                        </fieldset>

                        <div class="actions">
                            <Button type="submit" :disabled="exportForm.processing || !exportForm.entity" :loading="exportForm.processing">
                                {{ exportForm.processing ? t('export.starting') : t('export.start') }}
                            </Button>
                        </div>
                    </form>
                </Card>
            </div>

            <section>
                <h2 class="section-title" style="margin-bottom: 0.75rem">{{ t('history.title') }}</h2>
                <DataTable :columns="columns" :rows="rows" dense @row-click="open">
                    <template #cell-type="{ row }">
                        <span class="actions">
                            <Link :href="row.href" class="link">#{{ row.id }}</Link>
                            <Badge :variant="row.direction === 'import' ? 'brand' : 'neutral'" size="sm">
                                {{ t(`history.${row.direction}`) }}
                            </Badge>
                            <Badge v-if="row.scheduled" variant="info" size="sm">{{ t('history.scheduled') }}</Badge>
                        </span>
                    </template>
                    <template #cell-entity="{ row }">{{ t(`entities.${row.entity}`) }}</template>
                    <template #cell-file="{ row }">
                        <span class="muted">{{ row.fileName || row.format.toUpperCase() }}</span>
                    </template>
                    <template #cell-status="{ row }"><StatusBadge :status="row.status" /></template>
                    <template #cell-rows="{ row }">{{ formatNumber(row.totalRows) }}</template>
                    <template #cell-by="{ row }">{{ row.user || '' }}</template>
                    <template #cell-when="{ row }">{{ formatDate(row.createdAt) }}</template>
                    <template #empty>{{ t('history.empty') }}</template>
                </DataTable>
            </section>
        </div>
    </AppLayout>
</template>
