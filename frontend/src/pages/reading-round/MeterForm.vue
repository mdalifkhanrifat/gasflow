<script setup lang="ts">
import { Camera } from '@lucide/vue';
import { computed, onMounted, onUnmounted, ref, useTemplateRef } from 'vue';
import { ApiError, ApiValidationError, readJson } from '@/api/client';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import { shrinkPhoto } from '@/lib/shrinkPhoto';
import type { PeriodMeter, Reading } from '../readings/readings';
import { isReturned, readingValue, sendPhoto, sendReading } from './round';

// One meter: its number, a photo and a note, saved together. The server
// checks the reading; the page only warns of one that looks wrong.
const props = defineProps<{
    // The period (…/reading-periods/{period}).
    url: string;
    item: PeriodMeter;
    // Whether another meter follows it.
    hasNext: boolean;
}>();
const emit = defineEmits<{
    // The reading stands on the server, with its photo or not.
    saved: [reading: Reading, withPhoto: boolean];
    skip: [];
}>();
const { t, locale } = useLocale();
const field = useTemplateRef('field');
const file = useTemplateRef<HTMLInputElement>('file');
const written = ref('');
const note = ref('');
const photo = ref<Blob>();
const preview = ref('');
const busy = ref(false);
const error = ref('');
const photoError = ref('');
const refusal = ref('');
const returnReason = ref('');
// Saved already, while its photo is not.
const kept = ref<Reading>();
let key = { of: '', id: '' };

const value = computed(() => readingValue(String(written.value ?? '')));
const warning = computed(() => {
    if (
        value.value === null ||
        Number(value.value) >= Number(props.item.last_reading)
    ) {
        return '';
    }
    return t(props.item.rollover_max ? 'round.below_rollover' : 'round.below');
});

onMounted(async () => {
    field.value?.focus();
    if (!props.item.reading || !isReturned(props.item)) {
        return;
    }
    try {
        const answer = (await readJson(
            `${props.url}/readings/${props.item.reading.id}`,
        )) as { data: Reading };
        note.value ||= answer.data.note ?? '';
        returnReason.value =
            answer.data.decisions.findLast(
                ({ decision }) => decision === 'correction_requested',
            )?.reason ?? '';
    } catch {
        // It can be read again without the reason.
    }
});
onUnmounted(() => URL.revokeObjectURL(preview.value));

async function choosePhoto(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const taken = input.files?.[0];
    // The same file can then be chosen again.
    input.value = '';
    if (!taken || busy.value) {
        return;
    }
    busy.value = true;
    photoError.value = '';
    const smaller = await shrinkPhoto(taken);
    busy.value = false;
    if (!smaller) {
        photoError.value = t('round.photo_bad');
        return;
    }
    photo.value = smaller;
    URL.revokeObjectURL(preview.value);
    preview.value = URL.createObjectURL(smaller);
}

// The server's own words where it has any; else what the user can do.
const reasonOf = (failure: unknown): string =>
    failure instanceof ApiValidationError
        ? (failure.firstMessage ?? t('module.save_failed'))
        : failure instanceof ApiError
          ? t('module.save_failed')
          : t('round.no_connection');

async function addPhoto(reading: Reading): Promise<void> {
    if (photo.value) {
        try {
            await sendPhoto(props.url, reading.id, photo.value);
        } catch (failure) {
            kept.value = reading;
            photoError.value =
                failure instanceof ApiValidationError
                    ? (failure.firstMessage ?? '')
                    : '';
            return;
        }
    }
    emit('saved', reading, !!photo.value);
}

async function save(): Promise<void> {
    if (busy.value) {
        return;
    }
    error.value = '';
    refusal.value = '';
    if (value.value === null) {
        error.value = t('round.not_a_number');
        field.value?.focus();
        return;
    }
    const details = {
        reading: value.value,
        note: String(note.value ?? '').trim() || null,
    };
    // A key belongs to one reading: other details are another one.
    const of = JSON.stringify(details);
    if (key.of !== of) {
        key = { of, id: crypto.randomUUID() };
    }
    busy.value = true;
    try {
        await addPhoto(
            await sendReading(props.url, props.item, details, key.id),
        );
    } catch (failure) {
        const own =
            failure instanceof ApiValidationError
                ? failure.errors.reading?.[0]
                : undefined;
        if (own) {
            error.value = own;
        } else {
            refusal.value = reasonOf(failure);
        }
    } finally {
        busy.value = false;
    }
}

async function retryPhoto(): Promise<void> {
    if (kept.value && !busy.value) {
        busy.value = true;
        await addPhoto(kept.value);
        busy.value = false;
    }
}
</script>

<template>
    <form class="grid gap-4" @submit.prevent="save">
        <div>
            <h2 class="text-xl font-bold break-words text-ink">
                {{ item.flat?.code ?? t('meters.building_itself') }}
            </h2>
            <p class="text-sm break-words text-ink-muted">
                {{ item.meter.meter_number }}
            </p>
        </div>
        <p v-if="returnReason" class="text-sm text-ink">
            {{ t('round.reason').replace('{reason}', returnReason) }}
        </p>
        <p class="text-sm text-ink-muted">
            {{ t('round.last') }}:
            <strong class="text-lg text-ink tabular-nums">
                {{ formatNumber(Number(item.last_reading), locale, 6) }}
            </strong>
        </p>
        <template v-if="!kept">
            <FormField
                v-slot="{ control }"
                :label="t('round.now')"
                :hint="t('round.now_hint')"
                :error="error"
                required
            >
                <UiInput
                    v-bind="control"
                    ref="field"
                    v-model="written"
                    name="reading"
                    type="text"
                    inputmode="decimal"
                    autocomplete="off"
                    maxlength="24"
                    class="touch-reading w-full"
                />
            </FormField>
            <p
                v-if="warning && !error"
                role="status"
                class="text-sm text-danger"
            >
                {{ warning }}
            </p>
        </template>
        <img
            v-if="preview"
            :src="preview"
            :alt="t('round.photo_preview')"
            class="max-h-56 w-fit max-w-full rounded-panel border border-line"
        />
        <p v-if="kept" role="alert" class="text-sm text-danger">
            {{ t('round.photo_failed') }}
        </p>
        <p v-if="photoError" role="alert" class="text-sm text-danger">
            {{ photoError }}
        </p>
        <input
            ref="file"
            type="file"
            name="photo"
            accept="image/jpeg,image/png,image/webp"
            capture="environment"
            hidden
            @change="choosePhoto"
        />
        <button
            type="button"
            class="ui-button w-full"
            :disabled="busy"
            @click="file?.click()"
        >
            <Camera />
            {{ t(photo ? 'round.photo_again' : 'round.photo') }}
        </button>
        <template v-if="kept">
            <button
                type="button"
                class="ui-button ui-button-primary w-full"
                :disabled="busy"
                @click="retryPhoto"
            >
                {{ t('round.photo_retry') }}
            </button>
            <button
                type="button"
                class="ui-button w-full"
                :disabled="busy"
                @click="emit('saved', kept, false)"
            >
                {{ t('round.photo_leave') }}
            </button>
        </template>
        <template v-else>
            <FormField v-slot="{ control }" :label="t('meters.note')">
                <UiInput
                    v-bind="control"
                    v-model="note"
                    name="note"
                    maxlength="500"
                    class="w-full"
                />
            </FormField>
            <p v-if="refusal" role="alert" class="text-sm text-danger">
                {{ refusal }}
            </p>
            <button
                type="submit"
                class="ui-button ui-button-primary w-full"
                :disabled="busy"
            >
                {{ t(hasNext ? 'round.save_next' : 'round.save') }}
            </button>
            <button
                v-if="hasNext"
                type="button"
                class="ui-button w-full"
                :disabled="busy"
                @click="emit('skip')"
            >
                {{ t('round.skip') }}
            </button>
        </template>
    </form>
</template>
