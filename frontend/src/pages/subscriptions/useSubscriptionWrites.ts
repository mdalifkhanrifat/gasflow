import { useRecordWrite } from '@/composables/useRecordWrite';
import { type Subscription, subscriptionOf } from './subscriptions';

// A subscription write (platform.subscription.manage, D77): every answer is
// the subscription as the platform lists it, handed to `changed`.
export function useSubscriptionWrites(
    changed: (subscription: Subscription) => void,
) {
    return useRecordWrite(subscriptionOf, changed);
}
