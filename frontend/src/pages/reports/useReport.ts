import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { readJson } from '@/api/client';

export interface ReportMeta {
    organization: string;
    // Where the user reads the billing; the report is of all, or of one.
    buildings: { id: string; name: string }[];
}

// A report read again whenever a choice in the page's address changes, so
// that a link or the back button keeps what was chosen.
export function useReport<Report extends { meta: ReportMeta }>(
    path: string,
    choices: readonly string[],
) {
    const route = useRoute();
    const router = useRouter();
    const report = ref<Report>();
    const state = ref<'loading' | 'error' | 'ready'>('loading');
    const chosen = (key: string): string => String(route.query[key] ?? '');
    const query = computed(() =>
        new URLSearchParams(
            choices
                .filter((key) => chosen(key))
                .map((key) => [key, chosen(key)]),
        ).toString(),
    );

    async function load(): Promise<void> {
        const asked = query.value;
        try {
            const answer = (await readJson(
                `/api/v1/reports/${path}?${asked}`,
            )) as Report;
            // Another choice may be made meanwhile.
            if (asked === query.value) {
                report.value = answer;
                state.value = 'ready';
            }
        } catch {
            if (asked === query.value) {
                state.value = 'error';
            }
        }
    }
    watch(query, load, { immediate: true });

    const choose = (key: string, value: string): void =>
        void router.replace({
            query: { ...route.query, [key]: value || undefined },
        });

    return { report, state, load, chosen, choose };
}
