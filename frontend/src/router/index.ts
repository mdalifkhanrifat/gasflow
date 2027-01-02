import { shallowRef } from 'vue';
import {
    createRouter,
    createWebHistory,
    type RouteLocationRaw,
} from 'vue-router';
import { ConnectionError, onApiFailure } from '@/api/client';
import {
    ensureCurrentUser,
    forgetCurrentUser,
    loadCurrentUser,
    useAuth,
} from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';

declare module 'vue-router' {
    interface RouteMeta {
        // Reachable without signing in (landing, sign-in, status screens).
        public?: boolean;
        // Only for guests: a signed-in user goes on to the app.
        guestOnly?: boolean;
        statusScreen?: boolean;
        navigationRoute?: string;
        // Any one of these codes opens the page (useCan); else access denied.
        permission?: readonly string[];
        // The plan feature the page belongs to (D73-3); else "not in the plan".
        feature?: string;
    }
}

export const navigationFailure = shallowRef<{
    retryHref: string;
    resumeCurrentPage: boolean;
    // It needs the connection there is not: nothing went wrong.
    offline: boolean;
}>();

const router = createRouter({
    history: createWebHistory(import.meta.env.BASE_URL),
    scrollBehavior(to, _from, savedPosition) {
        return savedPosition ?? (to.hash ? { el: to.hash } : { top: 0 });
    },
    routes: [
        {
            path: '/',
            name: 'platform-dashboard',
            component: () => import('@/pages/dashboards/platform/Index.vue'),
        },
        {
            path: '/welcome',
            name: 'public-landing',
            component: () => import('@/pages/public/Landing.vue'),
            meta: { public: true },
        },
        {
            path: '/login',
            name: 'sign-in',
            component: () => import('@/pages/auth/SignIn.vue'),
            meta: { public: true, guestOnly: true },
        },
        {
            path: '/forgot-password',
            name: 'forgot-password',
            component: () => import('@/pages/auth/ForgotPassword.vue'),
            meta: { public: true, guestOnly: true },
        },
        {
            path: '/reset-password/:token',
            name: 'reset-password',
            component: () => import('@/pages/auth/ResetPassword.vue'),
            meta: { public: true },
        },
        {
            path: '/invitations/:membership',
            name: 'accept-invitation',
            component: () => import('@/pages/auth/AcceptInvitation.vue'),
            meta: { public: true },
        },
        {
            path: '/bill',
            name: 'customer-bill',
            component: () => import('@/pages/public/Bill.vue'),
            meta: { public: true },
        },
        {
            path: '/my-bills',
            name: 'customer-bills',
            component: () => import('@/pages/public/MyBills.vue'),
            meta: { public: true },
        },
        {
            path: '/two-factor/setup',
            name: 'two-factor-setup',
            component: () => import('@/pages/auth/TwoFactorSetup.vue'),
        },
        {
            path: '/error/403',
            name: 'access-denied',
            component: ServiceNotice,
            props: { mode: 'forbidden' },
            meta: { statusScreen: true, public: true },
        },
        {
            path: '/feature-unavailable',
            name: 'feature-unavailable',
            component: ServiceNotice,
            props: { mode: 'unavailable' },
            meta: { statusScreen: true, public: true },
        },
        {
            path: '/error/500',
            name: 'server-error',
            component: ServiceNotice,
            props: { mode: 'error' },
            meta: { statusScreen: true, public: true },
        },
        {
            path: '/maintenance',
            name: 'maintenance',
            component: ServiceNotice,
            props: { mode: 'maintenance' },
            meta: { statusScreen: true, public: true },
        },
        {
            path: '/organizations',
            name: 'organizations',
            component: () => import('@/pages/organizations/Index.vue'),
            meta: {
                permission: [
                    'organization.view',
                    'organization.create',
                    'platform.organization_directory',
                ],
            },
        },
        {
            path: '/buildings',
            name: 'buildings',
            component: () => import('@/pages/buildings/Index.vue'),
            meta: { permission: ['building.view'] },
        },
        {
            path: '/buildings/:building/flats',
            name: 'building-flats',
            component: () => import('@/pages/buildings/Flats.vue'),
            props: true,
            meta: { navigationRoute: 'buildings', permission: ['flat.view'] },
        },
        {
            path: '/buildings/:building/ownership',
            name: 'building-ownership',
            component: () => import('@/pages/buildings/Ownership.vue'),
            props: true,
            meta: {
                navigationRoute: 'ownerships',
                permission: ['ownership.view'],
            },
        },
        {
            // The menu's entry: the building chosen in the topbar, else the
            // Buildings page to pick one from.
            path: '/ownership',
            name: 'ownerships',
            component: () => import('@/pages/buildings/Ownership.vue'),
            meta: { permission: ['ownership.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-ownership',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/flats/:flat/occupancy',
            name: 'flat-occupancy',
            component: () => import('@/pages/buildings/Occupancy.vue'),
            props: true,
            meta: {
                navigationRoute: 'occupancies',
                permission: ['occupancy.view'],
            },
        },
        {
            // The menu's entry: the flats of the building chosen in the
            // topbar, each opening its occupancy, else the Buildings page.
            path: '/occupancy',
            name: 'occupancies',
            component: () => import('@/pages/buildings/Flats.vue'),
            meta: { permission: ['occupancy.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-flats',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/meters',
            name: 'building-meters',
            component: () => import('@/pages/meters/Index.vue'),
            props: true,
            meta: { navigationRoute: 'meters', permission: ['meter.view'] },
        },
        {
            // The menu's entry: the building chosen in the topbar, else the
            // Buildings page to pick one from.
            path: '/meters',
            name: 'meters',
            component: () => import('@/pages/meters/Index.vue'),
            meta: { permission: ['meter.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-meters',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/readings',
            name: 'building-readings',
            component: () => import('@/pages/readings/Index.vue'),
            props: true,
            meta: { navigationRoute: 'readings', permission: ['reading.view'] },
        },
        {
            // The menu's entry: the building chosen in the topbar, else the
            // Buildings page to pick one from.
            path: '/readings',
            name: 'readings',
            component: () => import('@/pages/readings/Index.vue'),
            meta: { permission: ['reading.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-readings',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            // For the phone of whoever takes the readings. It asks for the
            // building itself: a caretaker has no permission before that.
            path: '/read',
            name: 'reading-round',
            component: () => import('@/pages/reading-round/Index.vue'),
        },
        {
            path: '/buildings/:building/reconciliation',
            name: 'building-reconciliation',
            component: () => import('@/pages/reconciliation/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'reconciliation',
                permission: ['reconciliation.view'],
            },
        },
        {
            // The menu's entry, as for readings.
            path: '/reconciliation',
            name: 'reconciliation',
            component: () => import('@/pages/reconciliation/Index.vue'),
            meta: { permission: ['reconciliation.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-reconciliation',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/tariffs',
            name: 'building-tariffs',
            component: () => import('@/pages/tariffs/Rates.vue'),
            props: true,
            meta: {
                navigationRoute: 'tariffs',
                permission: ['tariff.view'],
            },
        },
        {
            path: '/buildings/:building/charges',
            name: 'building-charges',
            component: () => import('@/pages/tariffs/Charges.vue'),
            props: true,
            meta: {
                navigationRoute: 'tariffs',
                permission: ['tariff.view'],
            },
        },
        {
            path: '/buildings/:building/billing-schedule',
            name: 'building-billing-schedule',
            component: () => import('@/pages/tariffs/BillingSchedule.vue'),
            props: true,
            meta: {
                navigationRoute: 'tariffs',
                permission: ['tariff.view'],
            },
        },
        {
            // The menu's entry, as for readings.
            path: '/tariffs',
            name: 'tariffs',
            component: () => import('@/pages/tariffs/Rates.vue'),
            meta: { permission: ['tariff.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-tariffs',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/gas-supply',
            name: 'building-gas-supply',
            component: () => import('@/pages/supply/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'gas-supply',
                permission: ['gas_supply.view'],
            },
        },
        {
            // The menu's entry, as for readings.
            path: '/gas-supply',
            name: 'gas-supply',
            component: () => import('@/pages/supply/Index.vue'),
            meta: { permission: ['gas_supply.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-gas-supply',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/supply-changes',
            name: 'building-supply-changes',
            component: () => import('@/pages/supply/Changes.vue'),
            props: true,
            meta: {
                navigationRoute: 'supply-changes',
                permission: ['gas_supply.view'],
            },
        },
        {
            // The menu's entry, as for readings.
            path: '/supply-changes',
            name: 'supply-changes',
            component: () => import('@/pages/supply/Changes.vue'),
            meta: { permission: ['gas_supply.view'] },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-supply-changes',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/buildings/:building/setup',
            name: 'building-setup',
            component: () => import('@/pages/buildings/Setup.vue'),
            props: true,
            meta: {
                navigationRoute: 'setup',
                permission: ['setup.view'],
                feature: 'module.system_setup',
            },
        },
        {
            // The menu's entry: the building chosen in the topbar, else the
            // Buildings page to pick one from.
            path: '/setup',
            name: 'setup',
            component: () => import('@/pages/buildings/Setup.vue'),
            meta: {
                permission: ['setup.view'],
                feature: 'module.system_setup',
            },
            beforeEnter: () => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-setup',
                          params: { building: building.value.id },
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/customers',
            name: 'customers',
            component: () => import('@/pages/customers/Index.vue'),
            meta: { permission: ['customer.view'] },
        },
        {
            path: '/users',
            name: 'users',
            component: () => import('@/pages/users/Index.vue'),
            meta: { permission: ['membership.view'] },
        },
        {
            path: '/active-users',
            name: 'active-users',
            component: () => import('@/pages/active-users/Index.vue'),
            meta: { permission: ['membership.view'] },
        },
        {
            path: '/recycle-bin',
            name: 'recycle-bin',
            component: () => import('@/pages/recycle-bin/Index.vue'),
            meta: { permission: ['recycle_bin.view'] },
        },
        {
            path: '/settings',
            name: 'settings',
            component: () => import('@/pages/settings/Index.vue'),
            meta: { permission: ['organization.view'] },
        },
        {
            // What the organization tells its customers, and how (Phase 10C-2).
            path: '/settings/customer-messages',
            name: 'message-settings',
            component: () => import('@/pages/settings/CustomerMessages.vue'),
            meta: {
                navigationRoute: 'settings',
                permission: ['organization.view'],
            },
        },
        {
            // The accounts that take online payments (Phase 10D).
            path: '/settings/payment-gateways',
            name: 'payment-gateways',
            component: () => import('@/pages/settings/PaymentGateways.vue'),
            meta: {
                navigationRoute: 'settings',
                permission: ['payment_gateway.manage'],
            },
        },
        {
            path: '/access',
            name: 'access',
            component: () => import('@/pages/access/Index.vue'),
            meta: {
                permission: [
                    'building_access.view',
                    'building_membership.view',
                ],
            },
        },
        {
            // Every signed-in user reads the offered plans (D75-7).
            path: '/plans',
            name: 'plans',
            component: () => import('@/pages/plans/Index.vue'),
        },
        {
            // The license of this installation (Phase 11G).
            path: '/license',
            name: 'license',
            component: () => import('@/pages/license/Index.vue'),
            meta: { permission: ['platform.license.manage'] },
        },
        {
            // The meter type catalogue (D80): the platform's to change.
            path: '/meter-types',
            name: 'meter-types',
            component: () => import('@/pages/meter-types/Index.vue'),
            meta: { permission: ['platform.catalogue.manage'] },
        },
        {
            // Building subscriptions: the platform's every one, an owner's
            // of its own buildings (D77).
            path: '/subscriptions',
            name: 'subscriptions',
            component: () => import('@/pages/subscriptions/Index.vue'),
            meta: {
                permission: ['platform.subscription.view', 'subscription.view'],
                navigationRoute: 'plans',
            },
        },
        {
            // SaaS invoices and payments: the platform's every one, an
            // owner's of its own buildings (V7.37).
            path: '/saas-invoices',
            name: 'saas-invoices',
            component: () => import('@/pages/saas-invoices/Index.vue'),
            meta: {
                permission: ['platform.subscription.view', 'subscription.view'],
            },
        },
        {
            // The months a building is billed for (Phase 8B).
            path: '/buildings/:building/billing-cycles',
            name: 'building-billing-cycles',
            component: () => import('@/pages/billing/cycles/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'billing-cycles',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/billing-cycles/new',
            name: 'building-bill-month',
            component: () => import('@/pages/billing/cycles/Create.vue'),
            props: true,
            meta: {
                navigationRoute: 'billing-cycles',
                permission: ['billing.manage'],
            },
        },
        {
            path: '/buildings/:building/billing-cycles/:cycle/print',
            name: 'building-billing-cycle-print',
            component: () => import('@/pages/billing/cycles/Print.vue'),
            props: true,
            meta: {
                navigationRoute: 'billing-cycles',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/billing-cycles/:cycle',
            name: 'building-billing-cycle',
            component: () => import('@/pages/billing/cycles/Show.vue'),
            props: true,
            meta: {
                navigationRoute: 'billing-cycles',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/invoices',
            name: 'building-invoices',
            component: () => import('@/pages/billing/invoices/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'customer-invoices',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/invoices/:invoice',
            name: 'building-invoice',
            component: () => import('@/pages/billing/invoices/Show.vue'),
            props: true,
            meta: {
                navigationRoute: 'customer-invoices',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/payments',
            name: 'building-payments',
            component: () => import('@/pages/billing/payments/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'payments',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/payments/:payment',
            name: 'building-payment',
            component: () => import('@/pages/billing/payments/Show.vue'),
            props: true,
            meta: {
                navigationRoute: 'payments',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/refunds',
            name: 'building-refunds',
            component: () => import('@/pages/billing/refunds/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'payments',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/customer-messages',
            name: 'building-customer-messages',
            component: () => import('@/pages/billing/messages/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'customer-messages',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/customers/:customer/account',
            name: 'building-customer-account',
            component: () => import('@/pages/billing/accounts/Show.vue'),
            props: true,
            meta: {
                navigationRoute: 'payments',
                permission: ['billing.view'],
            },
        },
        {
            // The books of the organization, month by month (Phase 9G).
            path: '/ledger',
            name: 'ledger',
            component: () => import('@/pages/ledger/Index.vue'),
            meta: { permission: ['ledger.close'] },
        },
        {
            // Who changed what in the organization (Phase 11D).
            path: '/history',
            name: 'history',
            component: () => import('@/pages/history/Index.vue'),
            meta: { permission: ['audit.view'] },
        },
        {
            // Money reports: a building role sees its own buildings (Phase 11B).
            path: '/reports',
            name: 'reports',
            component: () => import('@/pages/reports/CashBook.vue'),
            meta: { permission: ['billing.view'] },
        },
        {
            path: '/reports/arrears',
            name: 'report-arrears',
            component: () => import('@/pages/reports/Arrears.vue'),
            meta: {
                navigationRoute: 'reports',
                permission: ['billing.view'],
            },
        },
        {
            path: '/ledger/:month/:account',
            name: 'ledger-account',
            component: () => import('@/pages/ledger/Account.vue'),
            props: true,
            meta: { navigationRoute: 'ledger', permission: ['ledger.close'] },
        },
        {
            path: '/buildings/:building/price-differences',
            name: 'building-price-differences',
            component: () =>
                import('@/pages/billing/price-differences/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'disputes',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/credit-notes',
            name: 'building-credit-notes',
            component: () => import('@/pages/billing/credit-notes/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'disputes',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/billing-disputes',
            name: 'building-disputes',
            component: () => import('@/pages/billing/disputes/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'disputes',
                permission: ['billing.view'],
            },
        },
        {
            path: '/buildings/:building/installation-agreements',
            name: 'building-installations',
            component: () => import('@/pages/billing/installations/Index.vue'),
            props: true,
            meta: {
                navigationRoute: 'installations',
                permission: ['billing.view'],
            },
        },
        {
            // The menu's entries, as for readings.
            path: '/billing/cycles',
            name: 'billing-cycles',
            component: () => import('@/pages/billing/cycles/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-billing-cycles',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/billing/invoices',
            name: 'customer-invoices',
            component: () => import('@/pages/billing/invoices/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-invoices',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/billing/payments',
            name: 'payments',
            component: () => import('@/pages/billing/payments/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-payments',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/billing/customer-messages',
            name: 'customer-messages',
            component: () => import('@/pages/billing/messages/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-customer-messages',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/billing/disputes',
            name: 'disputes',
            component: () => import('@/pages/billing/disputes/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-disputes',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/billing/installations',
            name: 'installations',
            component: () => import('@/pages/billing/installations/Index.vue'),
            meta: { permission: ['billing.view'], feature: 'module.billing' },
            beforeEnter: (to) => {
                const { building } = useWorkspace();
                return building.value
                    ? {
                          name: 'building-installations',
                          params: { building: building.value.id },
                          query: to.query,
                      }
                    : { name: 'buildings' };
            },
        },
        {
            path: '/choose-workspace',
            name: 'choose-workspace',
            component: () => import('@/pages/workspace/ChooseOrganization.vue'),
        },
        {
            path: '/profile',
            name: 'account-profile',
            component: () => import('@/pages/profile/Index.vue'),
        },
        {
            path: '/:pathMatch(.*)*',
            name: 'not-found',
            component: ServiceNotice,
            props: { mode: 'missing' },
            meta: { statusScreen: true, public: true },
        },
    ],
});

// Only a path inside the app, never another site, after signing in.
function afterSignInTarget(redirect: unknown): RouteLocationRaw {
    return typeof redirect === 'string' &&
        redirect.startsWith('/') &&
        !redirect.startsWith('//')
        ? redirect
        : { name: 'platform-dashboard' };
}

export function signInRoute(redirect?: string): RouteLocationRaw {
    return { name: 'sign-in', query: redirect ? { redirect } : {} };
}

router.beforeEach(async (to) => {
    if (to.meta.public && !to.meta.guestOnly) {
        return true;
    }

    await ensureCurrentUser();
    const { currentUser, fromPhone, isSignedIn, needsTwoFactor } = useAuth();

    // Known from the phone only: taking readings works, the rest needs the
    // server, which may answer by now.
    if (fromPhone.value && to.name !== 'reading-round') {
        try {
            await loadCurrentUser();
        } catch (error) {
            if (to.meta.guestOnly || to.name === 'platform-dashboard') {
                return { name: 'reading-round' };
            }
            throw error;
        }
    }

    if (to.meta.guestOnly) {
        return isSignedIn.value ? afterSignInTarget(to.query.redirect) : true;
    }

    if (!isSignedIn.value) {
        return signInRoute(to.fullPath);
    }

    // A role that requires two-factor reaches only its setup until it is on (D63).
    if (needsTwoFactor.value !== (to.name === 'two-factor-setup')) {
        return needsTwoFactor.value
            ? { name: 'two-factor-setup', query: { redirect: to.fullPath } }
            : afterSignInTarget(to.query.redirect);
    }

    if (
        to.name === 'platform-dashboard' &&
        currentUser.value?.only_takes_readings
    ) {
        return { name: 'reading-round' };
    }

    const { can, hasFeature } = useCan();
    if (can(to.meta.permission) && hasFeature(to.meta.feature)) {
        return true;
    }

    // Without a chosen organization a member of several is asked to choose
    // one, not told they have no access (D71-4).
    const { organization, organizations, platformSwitch } = useWorkspace();
    if (
        !organization.value &&
        !platformSwitch.value &&
        organizations.value.length > 1
    ) {
        return { name: 'choose-workspace', query: { redirect: to.fullPath } };
    }

    return can(to.meta.permission)
        ? { name: 'feature-unavailable' }
        : { name: 'access-denied' };
});

// Failures every page shares: an ended sign-in (401) goes back to the
// sign-in page and returns afterwards; a required admin without two-factor
// (403 `two_factor_required`) goes to its setup; a module outside the
// plan (403 `feature_unavailable`) is said in a toast; a locked license (423
// without a reason) only reads, which a toast says once.
onApiFailure((error) => {
    const route = router.currentRoute.value;

    if (error.status === 401 && useAuth().isSignedIn.value) {
        forgetCurrentUser();
        if (!route.meta.public) {
            void router.push(signInRoute(route.fullPath));
        }
    } else if (
        error.status === 403 &&
        error.reason === 'two_factor_required' &&
        route.name !== 'two-factor-setup'
    ) {
        void router.push({
            name: 'two-factor-setup',
            query: { redirect: route.fullPath },
        });
    } else if (error.status === 403 && error.reason === 'feature_unavailable') {
        useToast().notify(
            useLocale().t('service.unavailable_toast'),
            'warning',
        );
    } else if (error.status === 423 && error.reason === null) {
        useToast().notify(useLocale().t('auth.license_locked'), 'warning');
    }
});

router.onError((error, to, from) => {
    const offline = error instanceof ConnectionError || !navigator.onLine;
    if (!offline) {
        console.error(error);
    }
    navigationFailure.value = {
        retryHref: router.resolve(to.fullPath).href,
        resumeCurrentPage: !!from.name && !from.meta.statusScreen,
        offline,
    };
});

router.afterEach((_to, _from, failure) => {
    if (!failure) {
        navigationFailure.value = undefined;
    }
});

export default router;
