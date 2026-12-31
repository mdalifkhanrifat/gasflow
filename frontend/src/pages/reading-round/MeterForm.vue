<script setup lang="ts">
import { Camera } from '@lucide/vue';
import {
    computed,
    onMounted,
    onUnmounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useLocale } from '@/composables/useLocale';
import { useUnsent } from '@/composables/useUnsent';
import { formatNumber } from '@/lib/format';
import {
    type Draft,
    dropDraft,
    keepDraft,
    type Round,
    type RoundMeter,
    type Unsent,
} from '@/lib/phoneWork';
import { shrinkPhoto } from '@/lib/shrinkPhoto';
import { isOpen, isReturned, readingValue, writeDown } from './round';

// One meter: its number, a photo and a note, saved together on this phone and
// sent from there (useUnsent). The server checks the reading; the page only
// warns of one that looks wrong.
const props = defineProps<{
    round: Round;
    organization: string;
    item: RoundMeter;
    // What waits on this phone for this meter.
    waiting?: Unsent;
    // What was written here when the page was cut off.
    draft?: Draft;
    // Whether another meter follows it.
    hasNext: boolean;
}>();
const emit = defineEmits<{
    // It stands on the server, or on this phone until there is a connection.
    saved: [where: 'server' | 'phone'];
    skip: [];
}>();
const { t, locale } = useLocale();
const { unsent, inFlight, put, discard, send, hold } = useUnsent();
const field = useTemplateRef('field');
const file = useTemplateRef<HTMLInputElement>('file');
const written = ref(props.draft?.reading ?? props.waiting?.reading ?? '');
const note = ref(
    props.draft?.note ?? props.waiting?.note ?? props.item.returned?.note ?? '',
);
const photo = ref<Blob | null>(
    props.draft?.photo ?? props.waiting?.photo ?? null,
);
const preview = ref(photo.value ? URL.createObjectURL(photo.value) : '');
const busy = ref(false);
const error = ref('');
const photoError = ref('');
const refusal = ref(props.waiting?.refusal ?? '');

// Its reading is on the server already, while its photo is not.
const isPhotoOnly = () => (props.waiting?.sent ?? null) !== null;
const photoOnly = ref(isPhotoOnly());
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

onMounted(() => field.value?.focus());
onUnmounted(() => {
    clearTimeout(keeping);
    URL.revokeObjectURL(preview.value);
});

// Kept while it is written; the page above drops it when the user moves on.
let keeping: ReturnType<typeof setTimeout> | undefined;
watch([written, note, photo], () => {
    clearTimeout(keeping);
    if (photoOnly.value) {
        return;
    }
    keeping = setTimeout(() => {
        void keepDraft({
            user: props.round.user,
            period: props.round.period.id,
            placement: props.item.placement_id,
            reading: String(written.value ?? ''),
            note: String(note.value ?? ''),
            photo: photo.value,
            at: Date.now(),
        }).catch(() => undefined);
    }, 200);
});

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

const pause = (time: number) =>
    new Promise((resolve) => setTimeout(resolve, time));

// The user still stands at the meter, so the server's answer is worth a short
// wait; without one the reading goes from this phone later.
async function outcome(id: string): Promise<'server' | 'phone' | 'refused'> {
    const end = Date.now() + 3000;
    for (;;) {
        const item = unsent.value.find((one) => one.id === id);
        if (!item || (item.sent !== null && !item.refusal)) {
            return 'server';
        }
        if (item.refusal) {
            return 'refused';
        }
        if (!navigator.onLine || Date.now() > end) {
            return 'phone';
        }
        await pause(100);
    }
}

async function save(): Promise<void> {
    if (busy.value) {
        return;
    }
    error.value = '';
    refusal.value = '';
    if (!photoOnly.value && value.value === null) {
        error.value = t('round.not_a_number');
        field.value?.focus();
        return;
    }
    if (!props.waiting && !isOpen(props.item)) {
        refusal.value = t('round.read_meanwhile');
        return;
    }
    busy.value = true;
    try {
        let id: string;
        if (props.waiting && photoOnly.value) {
            id = props.waiting.id;
            await put({ ...props.waiting, photo: photo.value, refusal: '' });
        } else {
            ({ id } = await writeDown(
                props.round,
                props.organization,
                props.item,
                {
                    reading: value.value ?? '',
                    note: String(note.value ?? '').trim() || null,
                    photo: photo.value,
                },
                props.waiting,
            ));
        }
        clearTimeout(keeping);
        void dropDraft().catch(() => undefined);
        hold();
        void send();
        const where = await outcome(id);
        if (where === 'refused') {
            refusal.value = props.waiting?.refusal ?? '';
            photoOnly.value = isPhotoOnly();
            // Until it is changed or left; what is refused is not sent again.
            hold(id);
        } else {
            emit('saved', where);
        }
    } catch {
        refusal.value = t('round.not_kept');
    } finally {
        busy.value = false;
    }
}

async function leavePhoto(): Promise<void> {
    if (props.waiting) {
        await discard(props.waiting);
    }
    emit('saved', 'server');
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
        <p
            v-if="isReturned(item) && item.returned?.reason"
            class="text-sm text-ink"
        >
            {{ t('round.reason').replace('{reason}', item.returned.reason) }}
        </p>
        <p class="text-sm text-ink-muted">
            {{ t('round.last') }}:
            <strong class="text-lg text-ink tabular-nums">
                {{ formatNumber(Number(item.last_reading), locale, 6) }}
            </strong>
        </p>
        <p v-if="draft" role="status" class="text-sm text-ink">
            {{ t('round.restored') }}
        </p>
        <template v-if="!photoOnly">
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
                v-if="warning && !error && !refusal"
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
        <p v-if="photoOnly" role="alert" class="text-sm text-danger">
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
        <p v-if="refusal" role="alert" class="text-sm text-danger">
            {{ refusal }}
        </p>
        <template v-if="photoOnly">
            <button
                type="submit"
                class="ui-button ui-button-primary w-full"
                :disabled="busy"
            >
                {{ t('round.photo_retry') }}
            </button>
            <button
                type="button"
                class="ui-button w-full"
                :disabled="busy || inFlight === waiting?.id"
                @click="leavePhoto"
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
