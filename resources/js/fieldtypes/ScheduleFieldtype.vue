<script setup>
import { computed } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { Badge, Input } from '@statamic/cms/ui';
import { formatTime, fromLocalInput, nowLocalInput, timeZone, toLocalInput } from '../time.js';

const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose, update } = Fieldtype.use(emit, props);
defineExpose(expose);

const local = computed({
    get: () => toLocalInput(props.value),
    set: (value) => update(fromLocalInput(value)),
});

const changes = computed(() => props.meta?.changes ?? []);
const zone = timeZone();
const inputId = computed(() => props.id || `karelia-schedule-${props.handle}`);
</script>

<template>
    <div class="space-y-3 text-sm">
        <template v-if="meta.canSchedule === false || meta.published === false">
            <p class="text-gray-600 dark:text-gray-400">
                {{ meta.published === false
                    ? __('Only published entries can have scheduled changes.')
                    : __('You may see the changes scheduled for this entry, but not schedule one.') }}
            </p>
        </template>
        <template v-else>
            <Input
                :id="inputId"
                type="datetime-local"
                :model-value="local"
                :disabled="readOnly"
                :input-attrs="{ min: nowLocalInput(), 'aria-label': __('Date and time the changes go live'), 'data-karelia-schedule': '' }"
                @update:model-value="local = $event"
            />

            <p v-if="value" class="text-gray-700 dark:text-gray-300">
                {{ meta.revisions
                    ? __('When you save, everything that differs from the live entry, your working copy included, is scheduled for :time. Until then, visitors see the entry as it is now.', { time: formatTime(value) })
                    : __('When you save, your changes are scheduled for :time instead of going live. Until then, visitors see the entry as it is now.', { time: formatTime(value) }) }}
            </p>
            <p v-else class="text-gray-600 dark:text-gray-400">
                {{ __('Leave empty to publish your changes when you save. Choose a time to keep the live entry as it is until then.') }}
            </p>
            <p v-if="zone" class="text-xs text-gray-500 dark:text-gray-400">{{ __('Times are in your time zone, :zone.', { zone }) }}</p>
        </template>

        <div v-if="changes.length" class="border-t border-gray-200 dark:border-gray-700 pt-3">
            <div class="mb-2 font-medium text-gray-800 dark:text-gray-200">
                {{ changes.length === 1 ? __('1 change scheduled') : __(':count changes scheduled', { count: changes.length }) }}
            </div>
            <ul class="space-y-2">
                <li v-for="change in changes" :key="change.id" class="leading-snug">
                    <div class="font-medium tabular-nums">{{ formatTime(change.when) }}</div>
                    <div class="text-gray-600 dark:text-gray-400">{{ change.fields.join(', ') }}</div>
                    <Badge v-if="change.error" color="red" size="sm" :text="__('Could not be applied')" class="mt-1" />
                </li>
            </ul>
            <a :href="meta.listUrl" class="mt-3 inline-block text-blue-600 dark:text-blue-400 hover:underline">{{ __('Move or cancel in Scheduled Changes') }}</a>
        </div>
    </div>
</template>
