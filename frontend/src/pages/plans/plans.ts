import type { Locale } from '@/composables/useLocale';

// The plan catalogue as the API gives it (D75): GET /api/v1/plans (and
// /plans/{code}, and every write's answer) and GET /api/v1/features.
// Catalogue text comes in every supported language, English filling in for
// a missing one.
export type Translated = Record<Locale, string | null>;
export type BillingInterval = 'monthly' | 'yearly';
export const billingIntervals: readonly BillingInterval[] = [
    'monthly',
    'yearly',
];

export interface Feature {
    code: string;
    module: string;
    description: Translated;
    is_limitable: boolean;
    status: string;
    is_active: boolean;
}

export interface PlanFeature {
    feature: string;
    enabled: boolean;
    limit: number | null;
}

export interface PlanVersion {
    id: number;
    version_no: number;
    billing_interval: BillingInterval;
    price: string;
    currency: string;
    effective_from: string;
    // Inclusive; null runs on.
    effective_to: string | null;
    trial_days: number;
    status: 'draft' | 'active' | 'retired';
    is_active: boolean;
    features: PlanFeature[];
    // Only for platform.subscription.view.
    running_subscriptions?: number;
}

export interface Plan {
    code: string;
    name: Translated;
    description: Translated;
    status: 'draft' | 'active' | 'retired';
    is_active: boolean;
    // Newest first within each interval.
    versions: PlanVersion[];
    // Only for platform.catalogue.manage; empty for anyone else.
    templates: { feature: string; enabled: boolean }[];
    running_subscriptions?: number;
}

// The text in the user's language, else English, else empty.
export function textIn(text: Translated | undefined, locale: Locale): string {
    return text?.[locale] ?? text?.en ?? '';
}

export function planUrl(plan: Plan, suffix = ''): string {
    return `/api/v1/plans/${encodeURIComponent(plan.code)}${suffix}`;
}

export function versionUrl(
    plan: Plan,
    version: PlanVersion,
    suffix = '',
): string {
    return planUrl(plan, `/versions/${version.id}${suffix}`);
}

// Today on this device's calendar, as YYYY-MM-DD.
export function today(): string {
    return new Date().toLocaleDateString('en-CA');
}

// What the plan sells today in an interval: the offered version whose days
// cover today, else the next offered one (a price offered from a later day).
export function offeredVersion(
    plan: Plan,
    interval: BillingInterval,
    on: string = today(),
): PlanVersion | undefined {
    const offered = plan.versions.filter(
        (version) =>
            version.billing_interval === interval &&
            version.status === 'active',
    );
    return (
        offered.find(
            (version) =>
                version.effective_from <= on &&
                (version.effective_to === null || version.effective_to >= on),
        ) ??
        offered.filter((version) => version.effective_from > on).at(-1) ??
        offered[0]
    );
}

// The features a plan card shows: those of the offered version (monthly
// first), else the newest draft's, else the plan's defaults; null when the
// reader sees none of these (a draft plan for a non-manager never arrives).
export function featuresShown(plan: Plan): {
    source: 'version' | 'draft' | 'template';
    features: PlanFeature[];
} | null {
    const offered =
        offeredVersion(plan, 'monthly') ?? offeredVersion(plan, 'yearly');
    if (offered) {
        return { source: 'version', features: offered.features };
    }
    const draft = plan.versions.find((version) => version.status === 'draft');
    if (draft) {
        return { source: 'draft', features: draft.features };
    }
    if (plan.templates.length) {
        return {
            source: 'template',
            features: plan.templates.map((row) => ({ ...row, limit: null })),
        };
    }
    return null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

// The `data` of a JSON:API-style answer ({ data: ... }).
export function dataOf<T>(payload: unknown): T {
    if (!isRecord(payload) || !('data' in payload)) {
        throw new Error('Invalid plan catalogue response');
    }
    return payload.data as T;
}

// One plan of an answer. The API leaves out what the reader may not see
// (templates without platform.catalogue.manage); the page always gets lists.
function readPlan(value: unknown): Plan {
    const plan = value as Partial<Plan> & Pick<Plan, 'code'>;
    return {
        ...plan,
        versions: (plan.versions ?? []).map((version) => ({
            ...version,
            features: version.features ?? [],
        })),
        templates: plan.templates ?? [],
    } as Plan;
}

// The plan of a write's answer ({ data: plan }).
export function planOf(payload: unknown): Plan {
    return readPlan(dataOf<unknown>(payload));
}

// The catalogue's plans ({ data: [plan, ...] }).
export function plansOf(payload: unknown): Plan[] {
    return dataOf<unknown[]>(payload).map(readPlan);
}
