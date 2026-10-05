<script setup>
// Mapping templates: list, create, rename and edit, delete.
import { computed, ref } from 'vue';
import { t } from '../i18n.js';
import { AppLayout, Head, router, ui, useForm, fill, formatDate } from '../sdk.js';
import SelectInput from '../components/SelectInput.vue';

const props = defineProps({
    title: { type: String, default: '' },
    templates: { type: Array, default: () => [] },
    entities: { type: Array, required: true },
    urls: { type: Object, required: true },
});

const { PageHeader, Card, Button, Modal } = ui;

const editing = ref(null);
const open = ref(false);

const form = useForm({ entity: props.entities[0]?.key ?? '', name: '', mapping: {}, options: {} });

const entityOf = (key) => props.entities.find((entity) => entity.key === key);
const fields = computed(() => entityOf(form.entity)?.fields ?? []);
const entityOptions = computed(() => entityOf(form.entity)?.options ?? {});

const reset = (template = null) => {
    editing.value = template;
    form.clearErrors();
    form.entity = template?.entity ?? props.entities[0]?.key ?? '';
    form.name = template?.name ?? '';
    form.mapping = Object.fromEntries((entityOf(form.entity)?.fields ?? []).map((field) => [field.name, template?.mapping?.[field.name] ?? '']));
    form.options = Object.fromEntries(Object.entries(entityOf(form.entity)?.options ?? {}).map(([name, values]) => [name, template?.options?.[name] ?? values[0]]));
};

const create = () => {
    reset();
    open.value = true;
};

const edit = (template) => {
    reset(template);
    open.value = true;
};

const changeEntity = () => {
    form.mapping = Object.fromEntries(fields.value.map((field) => [field.name, '']));
    form.options = Object.fromEntries(Object.entries(entityOptions.value).map(([name, values]) => [name, values[0]]));
};

const close = () => {
    open.value = false;
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: close };
    if (editing.value) {
        form.put(fill(props.urls.update, '__id__', editing.value.id), options);
    } else {
        form.post(props.urls.store, options);
    }
};

const destroy = (template) => {
    if (window.confirm(t('templates.deleteConfirm', { name: template.name }))) {
        router.delete(fill(props.urls.destroy, '__id__', template.id), { preserveScroll: true });
    }
};

const mappedCount = (template) => Object.values(template.mapping ?? {}).filter((value) => value).length;
</script>

<template>
    <Head :title="t('templates.title')" />
    <AppLayout>
        <div class="csv-import-export">
            <PageHeader :title="t('templates.title')" :description="t('templates.description')">
                <template #actions>
                    <Button as="Link" :href="urls.index" variant="secondary" size="sm">{{ t('nav.back') }}</Button>
                    <Button size="sm" @click="create">{{ t('templates.new') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <p v-if="templates.length === 0" class="empty">{{ t('templates.empty') }}</p>
                <div v-else class="table-wrap">
                    <table class="plain">
                        <thead>
                            <tr>
                                <th scope="col">{{ t('templates.name') }}</th>
                                <th scope="col">{{ t('templates.entity') }}</th>
                                <th scope="col">{{ t('templates.columns') }}</th>
                                <th scope="col">{{ t('templates.updated') }}</th>
                                <th scope="col"><span class="sr-only">{{ t('templates.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="template in templates" :key="template.id">
                                <td><strong>{{ template.name }}</strong></td>
                                <td>{{ t(`entities.${template.entity}`) }}</td>
                                <td>{{ mappedCount(template) }}</td>
                                <td class="muted">{{ formatDate(template.updatedAt) }}</td>
                                <td>
                                    <div class="actions" style="justify-content: flex-end">
                                        <Button variant="secondary" size="xs" @click="edit(template)">{{ t('templates.editAction') }}</Button>
                                        <Button variant="ghost" size="xs" @click="destroy(template)">{{ t('templates.delete') }}</Button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Card>

            <Modal :show="open" max-width="2xl" @close="close">
                <div class="csv-import-export">
                    <form class="modal-body" @submit.prevent="save">
                        <h2 class="csv-import-export-modal-title">{{ editing ? t('templates.edit') : t('templates.new') }}</h2>

                        <div class="two-cols">
                            <div class="field">
                                <label class="label" for="cie-tpl-name">{{ t('templates.name') }}</label>
                                <input id="cie-tpl-name" v-model="form.name" class="text-input" maxlength="120" required />
                                <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
                            </div>
                            <div class="field">
                                <label class="label" for="cie-tpl-entity">{{ t('templates.entity') }}</label>
                                <SelectInput
                                    id="cie-tpl-entity"
                                    v-model="form.entity"
                                    :disabled="Boolean(editing)"
                                    :options="entities.map((entity) => ({ value: entity.key, label: t(`entities.${entity.key}`) }))"
                                    @update:model-value="changeEntity"
                                />
                            </div>
                        </div>

                        <div class="table-wrap">
                            <table class="plain">
                                <thead>
                                    <tr>
                                        <th scope="col">{{ t('map.field') }}</th>
                                        <th scope="col">{{ t('templates.header') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="field in fields" :key="field.name">
                                        <td><label :for="`cie-tpl-${field.name}`">{{ t(`fields.${field.name}`) }}</label></td>
                                        <td><input :id="`cie-tpl-${field.name}`" v-model="form.mapping[field.name]" class="text-input" maxlength="255" /></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p v-if="form.errors.mapping" class="error">{{ form.errors.mapping }}</p>

                        <div v-for="(values, name) in entityOptions" :key="name" class="field">
                            <label class="label" :for="`cie-tpl-option-${name}`">{{ t(`options.${name}`) }}</label>
                            <SelectInput
                                :id="`cie-tpl-option-${name}`"
                                v-model="form.options[name]"
                                :options="values.map((value) => ({ value, label: t(`options.${value}`) }))"
                            />
                        </div>

                        <div class="actions" style="justify-content: flex-end">
                            <Button variant="ghost" @click="close">{{ t('templates.cancel') }}</Button>
                            <Button type="submit" :disabled="form.processing" :loading="form.processing">{{ t('templates.save') }}</Button>
                        </div>
                    </form>
                </div>
            </Modal>
        </div>
    </AppLayout>
</template>
