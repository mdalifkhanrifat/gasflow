import { ref } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { dataOf, type Plan } from './plans';

// A plan write outside a form (status, defaults, discard): every answer is
// the whole plan, handed to `changed`; a refusal shows the server's reason
// (in the user's language) as a toast. Resolves to the plan, or null.
export function usePlanWrites(changed: (plan: Plan) => void) {
    const { t } = useLocale();
    const { notify } = useToast();
    const busy = ref(false);

    async function write(
        path: string,
        data: object,
        done: string,
        method: 'POST' | 'PUT' | 'DELETE' = 'PUT',
    ): Promise<Plan | null> {
        busy.value = true;
        try {
            const plan = dataOf<Plan>(await writeJson(path, data, method));
            changed(plan);
            notify(done);
            return plan;
        } catch (error) {
            notify(
                (error instanceof ApiValidationError && error.firstMessage) ||
                    t('module.save_failed'),
                'danger',
            );
            return null;
        } finally {
            busy.value = false;
        }
    }

    return { busy, write };
}
