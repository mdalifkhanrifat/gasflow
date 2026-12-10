import { type Locale, type Translate } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import {
    type BillingInterval,
    dataOf,
    type Plan,
    type PlanVersion,
    textIn,
    today,
    type Translated,
} from '../plans/plans';

// A building's subscription (D77) as the API gives it: a row of
// GET /api/v1/platform/subscriptions (with its organization) or of
// GET /api/v1/subscriptions (an owner's own buildings, without), and every
// platform write's answer ({ data: subscription }).
export interface Subscription {
    id: number;
    status: string;
    // Whether it is the building's running one (trial, active, past due, grace).
    is_running: boolean;
    starts_at: string;
    trial_ends_at: string | null;
    current_period_start: string | null;
    current_period_end: string | null;
    grace_ends_at: string | null;
    cancel_at_period_end: boolean;
    cancelled_at: string | null;
    ended_at: string | null;
    building: {
        id: string;
        code: string;
        name: string;
        city: string | null;
        is_deleted: boolean;
    };
    organization?: { id: string; code: string; name: string };
    plan: { code: string; name: Translated };
    version: {
        id: number;
        version_no: number;
        billing_interval: BillingInterval;
        price: string;
        currency: string;
        trial_days: number;
    };
}

export const subscriptionEntity = 'building_subscriptions';
export const platformSubscriptionsUrl = '/api/v1/platform/subscriptions';

// The statuses a running subscription may be moved to through the API; the
// status catalogue says which of them its current status allows.
export const movableStatuses = [
    'active',
    'past_due',
    'grace',
    'cancelled',
    'expired',
] as const;

export function subscriptionUrl(
    subscription: Subscription,
    suffix: string,
): string {
    return `${platformSubscriptionsUrl}/${subscription.id}/${suffix}`;
}

export function subscriptionOf(payload: unknown): Subscription {
    return dataOf<Subscription>(payload);
}

// "Basic, version 2 · Monthly · ৳1,500.00" (without the price for a
// narrow column).
export function subscriptionTerms(
    subscription: Subscription,
    locale: Locale,
    t: Translate,
    withPrice = true,
): string {
    const { version } = subscription;
    const terms = [
        t('subscriptions.plan_version')
            .replace('{plan}', textIn(subscription.plan.name, locale))
            .replace('{version}', formatNumber(version.version_no, locale)),
        t(`plans.interval.${version.billing_interval}`),
    ];
    if (withPrice) {
        terms.push(
            formatMoney(Number(version.price), locale, version.currency),
        );
    }
    return terms.join(' · ');
}

// The dates that matter now: a running one's trial, period or grace end;
// an ended one's start and end.
export function subscriptionDates(
    subscription: Subscription,
    locale: Locale,
    t: Translate,
): string {
    const date = (value: string) => formatDate(value, locale, true);
    if (!subscription.is_running) {
        return t('subscriptions.ran')
            .replace('{from}', date(subscription.starts_at))
            .replace(
                '{to}',
                date(
                    subscription.ended_at ??
                        subscription.cancelled_at ??
                        subscription.starts_at,
                ),
            );
    }
    if (subscription.status === 'grace' && subscription.grace_ends_at) {
        return t('subscriptions.grace_until').replace(
            '{date}',
            date(subscription.grace_ends_at),
        );
    }
    if (subscription.status === 'trial' && subscription.trial_ends_at) {
        return t('subscriptions.trial_until').replace(
            '{date}',
            date(subscription.trial_ends_at),
        );
    }
    const end = subscription.current_period_end;
    if (!end) {
        return '';
    }
    return t(
        subscription.cancel_at_period_end
            ? 'subscriptions.ends_on'
            : 'subscriptions.renews_on',
    ).replace('{date}', date(end));
}

// The version a building can subscribe to today in an interval: offered
// and its days covering today (the server checks on the building's calendar).
export function versionOnSale(
    plan: Plan,
    interval: BillingInterval,
    on: string = today(),
): PlanVersion | undefined {
    return plan.versions.find(
        (version) =>
            version.billing_interval === interval &&
            version.status === 'active' &&
            version.effective_from <= on &&
            (version.effective_to === null || version.effective_to >= on),
    );
}
