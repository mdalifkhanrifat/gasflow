import { computed, ref } from 'vue';
import { readJson } from '@/api/client';
import { readTablePage } from '@/lib/tableQuery';

// The record types of GET /api/v1/history/{type}/{record}, with their table.
export const historyEntities = {
    'plan-version': 'plan_versions',
    'saas-invoice': 'saas_invoices',
    subscription: 'building_subscriptions',
} as const;
export type HistoryType = keyof typeof historyEntities;

export interface HistoryEntry {
    id: string;
    at: string;
    operation: 'insert' | 'update' | 'hide' | 'restore';
    changes: { column: string; old: unknown; new: unknown }[];
    actor: 'user' | 'platform' | 'system';
    changed_by: string | null;
    reason: string | null;
    // Only with audit.view.
    device_kind?: string | null;
    ip_city?: string | null;
    ip_country?: string | null;
}

// The changes of one record, oldest first, a page at a time.
export function useRecordHistory(type: () => HistoryType, id: () => number) {
    const entries = ref<HistoryEntry[]>([]);
    const page = ref(0);
    const lastPage = ref(0);
    const loading = ref(false);
    const failed = ref(false);
    // An answer that arrives after a newer request is dropped.
    let latest = 0;

    async function read(next: number): Promise<void> {
        const request = ++latest;
        loading.value = true;
        failed.value = false;
        try {
            const result = readTablePage(
                await readJson(
                    `/api/v1/history/${type()}/${id()}?page=${next}`,
                ),
                (item) => item as HistoryEntry,
            );
            if (request !== latest) {
                return;
            }
            entries.value =
                next === 1 ? result.rows : [...entries.value, ...result.rows];
            page.value = result.page;
            lastPage.value = result.lastPage;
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

    return {
        entries,
        loading,
        failed,
        hasMore: computed(() => page.value < lastPage.value),
        load: () => read(1),
        more: () => read(page.value + 1),
        clear: () => {
            latest++;
            entries.value = [];
            loading.value = false;
            failed.value = false;
        },
    };
}
