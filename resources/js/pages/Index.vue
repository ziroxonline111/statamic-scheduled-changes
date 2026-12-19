<script setup>
import { computed, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Description, Header, Heading, Input, Panel } from '@statamic/cms/ui';
import { http } from '../http.js';
import { formatTime, fromLocalInput, nowLocalInput, relativeTime, timeZone, toLocalInput } from '../time.js';

const props = defineProps({
    changes: { type: Array, default: () => [] },
    multisite: { type: Boolean, default: false },
    scheduler: { type: Object, default: () => ({ lastRun: null, running: false }) },
    listUrl: String,
    baseUrl: String,
    cron: String,
});

const changes = ref(props.changes);
const scheduler = ref(props.scheduler);
const moving = ref(null);
const moveTo = ref('');
const confirming = ref(null);
const busy = ref(null);
const error = ref(null);
const rowError = ref({});
const zone = timeZone();

const overdue = computed(() => changes.value.filter((c) => c.due && !c.error));
const failed = computed(() => changes.value.filter((c) => c.error));
const edited = (change) => change.fields.filter((f) => f.edited);

function apply(data) {
    changes.value = data.changes;
    scheduler.value = data.scheduler;
}

function startMove(change) {
    confirming.value = null;
    moving.value = change.id;
    moveTo.value = toLocalInput(change.when);
    rowError.value = {};
}

async function saveMove(change) {
    busy.value = change.id;
    rowError.value = {};
    try {
        const response = await http().patch(`${props.baseUrl}/${change.id}`, { when: fromLocalInput(moveTo.value) });
        apply(response.data);
        moving.value = null;
        Statamic.$toast.success(__('Change moved'));
    } catch (e) {
        rowError.value = { [change.id]: e.response?.data?.errors?.when?.[0] ?? e.response?.data?.message ?? __('Something went wrong. Please try again.') };
    } finally {
        busy.value = null;
    }
}

async function cancel(change) {
    busy.value = change.id;
    rowError.value = {};
    try {
        const response = await http().delete(`${props.baseUrl}/${change.id}`);
        apply(response.data);
        confirming.value = null;
        Statamic.$toast.success(__('Change cancelled. The entry stays as it is now.'));
    } catch (e) {
        rowError.value = { [change.id]: e.response?.data?.message ?? __('Something went wrong. Please try again.') };
    } finally {
        busy.value = null;
    }
}

async function refresh() {
    try {
        apply((await http().get(props.listUrl)).data);
        error.value = null;
    } catch (e) {
        error.value = e.response?.data?.message ?? __('Something went wrong. Please try again.');
    }
}

function copyCron() {
    navigator.clipboard?.writeText(props.cron).then(() => Statamic.$toast.success(__('Copied')));
}
</script>

<template>
    <Head :title="__('Scheduled Changes')" />

    <div class="max-w-page mx-auto" data-max-width-wrapper>
        <Header :title="__('Scheduled Changes')" icon="time-clock">
            <Button icon="sync" :text="__('Refresh')" @click="refresh" />
        </Header>

        <Description
            class="-mt-4 mb-6"
            :text="__('Changes to published entries that go live at a set time. Until then, visitors see each entry as it is now. To schedule one, open a published entry, choose a time under Schedule changes and save.')"
        />

        <Alert v-if="error" variant="error" class="mb-6" :text="error" />

        <Alert v-if="failed.length" variant="error" class="mb-6" :heading="__('Some changes could not be applied')" :text="__('They are tried again every minute. The reason is shown with each change and in the site\'s log.')" />

        <Alert v-if="changes.length && !scheduler.running" variant="warning" class="mb-6">
            <Heading :text="overdue.length ? __('Waiting for the scheduler') : __('Laravel\'s scheduler is not running')" />
            <Description>
                {{ overdue.length
                    ? __('Changes whose time has come go live with the next visit to the site, or when the scheduler runs.')
                    : __('Changes go live with the first visit to the site after their time. To have them go live on the minute, also when nobody visits, add this line to the server\'s crontab, with the folder of your site in place of /path-to-your-site:') }}
            </Description>
            <div class="mt-2 flex flex-wrap items-center gap-2">
                <code class="text-xs break-all">{{ cron }}</code>
                <Button size="xs" icon="clipboard" :text="__('Copy')" @click="copyCron" />
            </div>
        </Alert>

        <Panel v-if="!changes.length">
            <div class="flex flex-col items-center gap-2 px-6 py-12 text-center">
                <Heading :text="__('No scheduled changes')" size="lg" />
                <p class="max-w-md text-sm text-gray-600 dark:text-gray-400">
                    {{ __('Open a published entry, make your changes, choose a time under Schedule changes in the sidebar and save. The change waits here until its time.') }}
                </p>
            </div>
        </Panel>

        <Panel v-else :heading="changes.length === 1 ? __('1 upcoming change') : __(':count upcoming changes', { count: changes.length })">
            <ul class="divide-y divide-gray-200 dark:divide-gray-800">
                <li v-for="change in changes" :key="change.id" class="px-4 py-4" :data-change="change.id">
                    <div class="grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)_auto]">
                        <div>
                            <div class="font-medium tabular-nums">{{ formatTime(change.when) }}</div>
                            <div class="text-sm text-gray-600 dark:text-gray-400">{{ relativeTime(change.when) }}</div>
                            <Badge v-if="change.error" color="red" size="sm" class="mt-1" :text="__('Could not be applied')" />
                            <Badge v-else-if="change.due" color="amber" size="sm" class="mt-1" :text="__('Due')" />
                        </div>

                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <a :href="change.entry.editUrl" class="font-medium hover:underline break-words">{{ change.entry.title }}</a>
                                <Badge size="sm" :text="change.entry.collection" />
                                <Badge v-if="change.entry.site" size="sm" color="sky" :text="change.entry.site" />
                            </div>
                            <ul class="mt-2 space-y-1 text-sm">
                                <li v-for="field in change.fields" :key="field.label" class="flex flex-wrap items-baseline gap-x-2">
                                    <span class="font-medium">{{ field.label }}</span>
                                    <span v-if="field.from !== null || field.to !== null" class="text-gray-600 dark:text-gray-400 break-words min-w-0">
                                        <span class="line-through decoration-gray-400">{{ field.from ?? __('empty') }}</span>
                                        <span aria-hidden="true"> → </span>
                                        <span class="sr-only">{{ __('becomes') }}</span>
                                        <span class="text-gray-900 dark:text-gray-100">{{ field.to ?? __('empty') }}</span>
                                    </span>
                                    <span v-else class="text-gray-600 dark:text-gray-400">{{ __('changed') }}</span>
                                    <Badge v-if="field.edited" color="amber" size="sm" :text="__('Edited since')" />
                                </li>
                            </ul>
                            <p v-if="edited(change).length" class="mt-2 text-sm text-amber-800 dark:text-amber-300">
                                {{ __('Someone has edited :fields in the live entry since this was scheduled. The scheduled value replaces it.', { fields: edited(change).map((f) => f.label).join(', ') }) }}
                            </p>
                            <p v-if="change.error" class="mt-2 text-sm text-red-700 dark:text-red-400">{{ change.error }}</p>
                            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                {{ change.scheduledBy
                                    ? __('Scheduled by :name, :time', { name: change.scheduledBy, time: formatTime(change.scheduledAt) })
                                    : __('Scheduled :time', { time: formatTime(change.scheduledAt) }) }}
                            </p>
                        </div>

                        <div class="flex flex-wrap items-start gap-2 md:justify-end">
                            <template v-if="moving === change.id">
                                <form class="flex flex-col gap-2" @submit.prevent="saveMove(change)">
                                    <Input
                                        type="datetime-local"
                                        :model-value="moveTo"
                                        :input-attrs="{ min: nowLocalInput(), 'aria-label': __('New date and time for :entry', { entry: change.entry.title }) }"
                                        @update:model-value="moveTo = $event"
                                    />
                                    <div class="flex gap-2">
                                        <Button type="submit" variant="primary" size="sm" :text="__('Save time')" :loading="busy === change.id" :disabled="!moveTo" />
                                        <Button size="sm" :text="__('Keep time')" @click="moving = null" />
                                    </div>
                                </form>
                            </template>
                            <template v-else-if="confirming === change.id">
                                <div class="flex flex-col gap-2 md:items-end">
                                    <span class="text-sm">{{ __('Cancel this change? The entry stays as it is now.') }}</span>
                                    <div class="flex gap-2">
                                        <Button variant="danger" size="sm" :text="__('Cancel change')" :loading="busy === change.id" @click="cancel(change)" />
                                        <Button size="sm" :text="__('Keep it')" @click="confirming = null" />
                                    </div>
                                </div>
                            </template>
                            <template v-else>
                                <Button v-if="change.canMove" size="sm" icon="calendar-date" :text="__('Move')" @click="startMove(change)" />
                                <Button v-if="change.canCancel" size="sm" icon="x" :text="__('Cancel')" @click="confirming = change.id; moving = null" />
                                <span v-if="!change.canMove && !change.canCancel" class="text-sm text-gray-500 dark:text-gray-400">{{ __('View only') }}</span>
                            </template>
                        </div>
                    </div>
                    <Alert v-if="rowError[change.id]" variant="error" class="mt-3" :text="rowError[change.id]" />
                </li>
            </ul>
        </Panel>

        <p v-if="zone" class="mt-4 mb-8 text-xs text-gray-500 dark:text-gray-400">{{ __('Times are in your time zone, :zone.', { zone }) }}</p>
    </div>
</template>
