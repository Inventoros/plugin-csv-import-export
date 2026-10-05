<script setup>
// Scheduled exports: daily or weekly, by email or to a storage disk.
import { ref } from 'vue';
import { t } from '../i18n.js';
import { AppLayout, Head, router, ui, useForm, fill, formatDate } from '../sdk.js';
import SelectInput from '../components/SelectInput.vue';

const props = defineProps({
    title: { type: String, default: '' },
    schedules: { type: Array, default: () => [] },
    entities: { type: Array, required: true },
    formats: { type: Array, required: true },
    disks: { type: Array, default: () => [] },
    defaultPath: { type: String, required: true },
    timezone: { type: String, default: 'UTC' },
    urls: { type: Object, required: true },
});

const { PageHeader, Card, Button, Badge, Modal } = ui;

const placeholders = ['{entity}', '{date}', '{time}', '{format}'];
const days = [0, 1, 2, 3, 4, 5, 6];

const editing = ref(null);
const open = ref(false);

const blank = () => ({
    name: '',
    entity: props.entities[0]?.key ?? '',
    format: props.formats[0] ?? 'csv',
    frequency: 'daily',
    day_of_week: '1',
    time_of_day: '06:00',
    destination: 'email',
    recipients: '',
    disk: props.disks[0] ?? '',
    path: props.defaultPath,
    is_active: true,
});

const form = useForm(blank());

const fillFrom = (schedule) => {
    const values = schedule
        ? {
            name: schedule.name,
            entity: schedule.entity,
            format: schedule.format,
            frequency: schedule.frequency,
            day_of_week: String(schedule.dayOfWeek ?? 1),
            time_of_day: schedule.timeOfDay,
            destination: schedule.destination,
            recipients: (schedule.recipients ?? []).join(', '),
            disk: schedule.disk ?? props.disks[0] ?? '',
            path: schedule.path ?? props.defaultPath,
            is_active: schedule.isActive,
        }
        : blank();
    Object.assign(form, values);
    form.clearErrors();
};

const create = () => {
    editing.value = null;
    fillFrom(null);
    open.value = true;
};

const edit = (schedule) => {
    editing.value = schedule;
    fillFrom(schedule);
    open.value = true;
};

const close = () => {
    open.value = false;
};

const save = () => {
    const options = { preserveScroll: true, onSuccess: close };
    form.transform((data) => ({ ...data, day_of_week: data.frequency === 'weekly' ? Number(data.day_of_week) : null }));
    if (editing.value) {
        form.put(fill(props.urls.update, '__id__', editing.value.id), options);
    } else {
        form.post(props.urls.store, options);
    }
};

const runNow = (schedule) => router.post(fill(props.urls.run, '__id__', schedule.id), {}, { preserveScroll: true });

const destroy = (schedule) => {
    if (window.confirm(t('schedules.deleteConfirm', { name: schedule.name }))) {
        router.delete(fill(props.urls.destroy, '__id__', schedule.id), { preserveScroll: true });
    }
};

const when = (schedule) => (schedule.frequency === 'weekly'
    ? t('schedules.weeklyAt', { day: t(`schedules.days.${schedule.dayOfWeek ?? 1}`), time: schedule.timeOfDay })
    : t('schedules.dailyAt', { time: schedule.timeOfDay }));

const resultVariant = (status) => ({ sent: 'success', stored: 'success', skipped: 'warning', failed: 'danger' }[status] ?? 'neutral');
</script>

<template>
    <Head :title="t('schedules.title')" />
    <AppLayout>
        <div class="csv-import-export">
            <PageHeader :title="t('schedules.title')" :description="t('schedules.description', { timezone })">
                <template #actions>
                    <Button as="Link" :href="urls.index" variant="secondary" size="sm">{{ t('nav.back') }}</Button>
                    <Button v-if="entities.length > 0" size="sm" @click="create">{{ t('schedules.new') }}</Button>
                </template>
            </PageHeader>

            <Card>
                <p v-if="schedules.length === 0" class="empty">{{ t('schedules.empty') }}</p>
                <div v-else class="table-wrap">
                    <table class="plain">
                        <thead>
                            <tr>
                                <th scope="col">{{ t('schedules.name') }}</th>
                                <th scope="col">{{ t('schedules.entity') }}</th>
                                <th scope="col">{{ t('schedules.when') }}</th>
                                <th scope="col">{{ t('schedules.destination') }}</th>
                                <th scope="col">{{ t('schedules.next') }}</th>
                                <th scope="col">{{ t('schedules.last') }}</th>
                                <th scope="col"><span class="sr-only">{{ t('templates.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="schedule in schedules" :key="schedule.id">
                                <td>
                                    <strong>{{ schedule.name }}</strong>
                                    <Badge v-if="!schedule.isActive" variant="warning" size="sm" style="margin-left: 0.5rem">{{ t('schedules.paused') }}</Badge>
                                </td>
                                <td>{{ t(`entities.${schedule.entity}`) }} <span class="muted">{{ schedule.format.toUpperCase() }}</span></td>
                                <td>{{ when(schedule) }}</td>
                                <td>
                                    <span v-if="schedule.destination === 'email'">{{ (schedule.recipients ?? []).join(', ') }}</span>
                                    <span v-else class="mono">{{ schedule.disk }}: {{ schedule.path || defaultPath }}</span>
                                </td>
                                <td class="muted">{{ schedule.isActive ? formatDate(schedule.nextRunAt) : '' }}</td>
                                <td>
                                    <Badge v-if="schedule.lastStatus" :variant="resultVariant(schedule.lastStatus)" size="sm">
                                        {{ t(`schedules.result.${schedule.lastStatus}`) }}
                                    </Badge>
                                    <span v-else class="muted">{{ t('schedules.never') }}</span>
                                    <div v-if="schedule.lastMessage" class="help">{{ schedule.lastMessage }}</div>
                                </td>
                                <td>
                                    <div class="actions" style="justify-content: flex-end">
                                        <Button variant="secondary" size="xs" @click="runNow(schedule)">{{ t('schedules.runNow') }}</Button>
                                        <Button variant="secondary" size="xs" @click="edit(schedule)">{{ t('schedules.editAction') }}</Button>
                                        <Button variant="ghost" size="xs" @click="destroy(schedule)">{{ t('schedules.delete') }}</Button>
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
                        <h2 class="csv-import-export-modal-title">{{ editing ? t('schedules.edit') : t('schedules.new') }}</h2>

                        <div class="field">
                            <label class="label" for="cie-sch-name">{{ t('schedules.name') }}</label>
                            <input id="cie-sch-name" v-model="form.name" class="text-input" maxlength="120" required />
                            <p v-if="form.errors.name" class="error">{{ form.errors.name }}</p>
                        </div>

                        <div class="two-cols">
                            <div class="field">
                                <label class="label" for="cie-sch-entity">{{ t('schedules.entity') }}</label>
                                <SelectInput id="cie-sch-entity" v-model="form.entity" :options="entities.map((entity) => ({ value: entity.key, label: t(`entities.${entity.key}`) }))" />
                                <p v-if="form.errors.entity" class="error">{{ form.errors.entity }}</p>
                            </div>
                            <div class="field">
                                <label class="label" for="cie-sch-format">{{ t('schedules.format') }}</label>
                                <SelectInput id="cie-sch-format" v-model="form.format" :options="formats.map((format) => ({ value: format, label: format.toUpperCase() }))" />
                            </div>
                        </div>

                        <div class="two-cols">
                            <div class="field">
                                <label class="label" for="cie-sch-frequency">{{ t('schedules.frequency') }}</label>
                                <SelectInput id="cie-sch-frequency" v-model="form.frequency" :options="[{ value: 'daily', label: t('schedules.daily') }, { value: 'weekly', label: t('schedules.weekly') }]" />
                            </div>
                            <div v-if="form.frequency === 'weekly'" class="field">
                                <label class="label" for="cie-sch-day">{{ t('schedules.dayOfWeek') }}</label>
                                <SelectInput id="cie-sch-day" v-model="form.day_of_week" :options="days.map((day) => ({ value: String(day), label: t(`schedules.days.${day}`) }))" />
                                <p v-if="form.errors.day_of_week" class="error">{{ form.errors.day_of_week }}</p>
                            </div>
                            <div class="field">
                                <label class="label" for="cie-sch-time">{{ t('schedules.time') }}</label>
                                <input id="cie-sch-time" v-model="form.time_of_day" class="text-input" type="time" required />
                                <p v-if="form.errors.time_of_day" class="error">{{ form.errors.time_of_day }}</p>
                            </div>
                        </div>

                        <fieldset class="field">
                            <legend class="label">{{ t('schedules.destination') }}</legend>
                            <div class="radio-row">
                                <label><input v-model="form.destination" type="radio" value="email" /> {{ t('schedules.email') }}</label>
                                <label><input v-model="form.destination" type="radio" value="storage" :disabled="disks.length === 0" /> {{ t('schedules.storage') }}</label>
                            </div>
                        </fieldset>

                        <div v-if="form.destination === 'email'" class="field">
                            <label class="label" for="cie-sch-recipients">{{ t('schedules.recipients') }}</label>
                            <input id="cie-sch-recipients" v-model="form.recipients" class="text-input" type="text" />
                            <p class="help">{{ t('schedules.recipientsHelp') }}</p>
                            <p v-if="form.errors.recipients" class="error">{{ form.errors.recipients }}</p>
                            <p v-for="(message, key) in Object.fromEntries(Object.entries(form.errors).filter(([name]) => name.startsWith('recipients.')))" :key="key" class="error">{{ message }}</p>
                        </div>

                        <div v-else class="two-cols">
                            <div class="field">
                                <label class="label" for="cie-sch-disk">{{ t('schedules.disk') }}</label>
                                <SelectInput id="cie-sch-disk" v-model="form.disk" :options="disks.map((disk) => ({ value: disk, label: disk }))" />
                                <p v-if="disks.length === 0" class="help">{{ t('schedules.noDisks') }}</p>
                                <p v-if="form.errors.disk" class="error">{{ form.errors.disk }}</p>
                            </div>
                            <div class="field">
                                <label class="label" for="cie-sch-path">{{ t('schedules.path') }}</label>
                                <input id="cie-sch-path" v-model="form.path" class="text-input mono" maxlength="255" />
                                <p class="help">{{ t('schedules.pathHelp') }} <span class="mono">{{ placeholders.join(' ') }}</span></p>
                                <p v-if="form.errors.path" class="error">{{ form.errors.path }}</p>
                            </div>
                        </div>

                        <label class="check-row">
                            <input v-model="form.is_active" type="checkbox" />
                            <span class="label">{{ t('schedules.active') }}</span>
                        </label>

                        <div class="actions" style="justify-content: flex-end">
                            <Button variant="ghost" @click="close">{{ t('schedules.cancel') }}</Button>
                            <Button type="submit" :disabled="form.processing" :loading="form.processing">{{ t('schedules.save') }}</Button>
                        </div>
                    </form>
                </div>
            </Modal>
        </div>
    </AppLayout>
</template>
