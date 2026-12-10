import { ref } from 'vue';
import { ApiValidationError, writeJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { type Subscription, subscriptionOf } from './subscriptions';

// A subscription write (platform.subscription.manage, D77): every answer is
// the subscription as the platform lists it, handed to `changed`; a refusal
// shows the server's reason (in the user's language) as a toast, unless the
// caller asks for it back to show beside a form's fields. Resolves to the
// subscription, or null.
export function useSubscriptionWrites(
    changed: (subscription: Subscription) => void,
) {
    const { t } = useLocale();
    const { notify } = useToast();
    const busy = ref(false);

    async function write(
        path: string,
        data: object,
        done: string,
        options: {
            method?: 'POST' | 'PUT';
            onInvalid?: (error: ApiValidationError) => void;
        } = {},
    ): Promise<Subscription | null> {
        busy.value = true;
        try {
            const subscription = subscriptionOf(
                await writeJson(path, data, options.method ?? 'PUT'),
            );
            changed(subscription);
            notify(done);
            return subscription;
        } catch (error) {
            if (error instanceof ApiValidationError && options.onInvalid) {
                options.onInvalid(error);
            } else {
                notify(
                    (error instanceof ApiValidationError &&
                        error.firstMessage) ||
                        t('module.save_failed'),
                    'danger',
                );
            }
            return null;
        } finally {
            busy.value = false;
        }
    }

    return { busy, write };
}
