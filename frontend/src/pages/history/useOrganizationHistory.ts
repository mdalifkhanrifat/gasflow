import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { readJson } from '@/api/client';
import type { HistoryEntry } from '@/composables/useRecordHistory';

export interface OrganizationChange extends HistoryEntry {
    // The table; its word is history.entity.<table>.
    entity: string;
    // What people call the record; null for one the reader may not see.
    name: string | null;
    building: string | null;
}

interface Answer {
    data: OrganizationChange[];
    meta: {
        next_cursor: string | null;
        areas: string[];
        people: { id: string; name: string }[];
    };
}

const choices = ['area', 'person', 'from', 'to'] as const;
export type Choice = (typeof choices)[number];

// What changed in the organization, the latest first, a page at a time. The
// choices are in the page's address, so a link or the back button keeps them.
export function useOrganizationHistory() {
    const route = useRoute();
    const router = useRouter();
    const entries = ref<OrganizationChange[]>([]);
    const meta = ref<Answer['meta']>();
    const loading = ref(false);
    const failed = ref(false);
    const chosen = (key: Choice): string => String(route.query[key] ?? '');
    const query = computed(() =>
        new URLSearchParams(
            choices
                .filter((key) => chosen(key))
                .map((key) => [key, chosen(key)]),
        ).toString(),
    );
    // An answer that arrives after a newer request is dropped.
    let latest = 0;

    async function read(cursor: string | null): Promise<void> {
        const request = ++latest;
        loading.value = true;
        failed.value = false;
        const next = cursor ? `&cursor=${encodeURIComponent(cursor)}` : '';
        try {
            const answer = (await readJson(
                `/api/v1/history?${query.value}${next}`,
            )) as Answer;
            if (request !== latest) {
                return;
            }
            entries.value = cursor
                ? [...entries.value, ...answer.data]
                : answer.data;
            meta.value = answer.meta;
        } catch {
            if (request === latest) {
                failed.value = true;
            }
        } finally {
            if (request === latest) {
                loading.value = false;
            }
        }
    }

    watch(
        query,
        () => {
            entries.value = [];
            void read(null);
        },
        { immediate: true },
    );

    return {
        entries,
        meta,
        loading,
        failed,
        hasMore: computed(() => Boolean(meta.value?.next_cursor)),
        more: () =>
            read(
                entries.value.length ? (meta.value?.next_cursor ?? null) : null,
            ),
        chosen,
        choose: (key: Choice, value: string): void =>
            void router.replace({
                query: { ...route.query, [key]: value || undefined },
            }),
    };
}
