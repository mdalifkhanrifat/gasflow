import {
    Activity,
    ArrowLeftRight,
    BadgeCheck,
    Bell,
    BookOpen,
    Building,
    Building2,
    CalendarRange,
    Camera,
    ChartColumn,
    Contact,
    CreditCard,
    DoorOpen,
    FileChartColumn,
    FileText,
    Flag,
    Flame,
    Replace,
    Gauge,
    Globe,
    Hammer,
    HeartHandshake,
    History,
    KeyRound,
    Layers,
    LayoutDashboard,
    MonitorSmartphone,
    ListChecks,
    Package,
    Plug,
    ReceiptText,
    ScrollText,
    Settings,
    Trash2,
    Tag,
    Users,
    Wallet,
    Workflow,
} from '@lucide/vue';

export const dashboardNavigationItem = {
    label: 'navigation.dashboard',
    icon: LayoutDashboard,
    route: 'platform-dashboard',
} as const;

// An item's `permission` (any one code) and a group's or item's `feature`
// (a plan feature, D73-3) leave out what the context may not open (useCan's
// canOpen), and so does `needsOrganization` while none is chosen (platform
// staff hold the permission without one); pages still to come (no route)
// stay listed unless their feature is missing.
export const navigation = [
    {
        label: 'navigation.platform',
        icon: Layers,
        items: [
            {
                label: 'navigation.organizations',
                icon: Building2,
                route: 'organizations',
                permission: [
                    'organization.view',
                    'organization.create',
                    'platform.organization_directory',
                ],
            },
            {
                label: 'navigation.access',
                icon: KeyRound,
                route: 'access',
                permission: [
                    'building_access.view',
                    'building_membership.view',
                ],
            },
            { label: 'navigation.plans', icon: Package, route: 'plans' },
            {
                label: 'navigation.meter_types',
                icon: Gauge,
                route: 'meter-types',
                permission: ['platform.catalogue.manage'],
            },
            {
                label: 'navigation.saas_invoices',
                icon: ReceiptText,
                route: 'saas-invoices',
                permission: ['platform.subscription.view', 'subscription.view'],
            },
            {
                label: 'navigation.licensing',
                icon: BadgeCheck,
                route: 'license',
                permission: ['platform.license.manage'],
            },
            {
                label: 'navigation.users',
                icon: Users,
                route: 'users',
                permission: ['membership.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.active_users',
                icon: MonitorSmartphone,
                route: 'active-users',
                permission: ['membership.view'],
                needsOrganization: true,
            },
        ],
    },
    {
        label: 'navigation.operations',
        icon: Workflow,
        items: [
            {
                label: 'navigation.setup',
                icon: ListChecks,
                route: 'setup',
                permission: ['setup.view'],
                feature: 'module.system_setup',
                needsOrganization: true,
            },
            {
                label: 'navigation.buildings',
                icon: Building,
                route: 'buildings',
                permission: ['building.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.customers',
                icon: Contact,
                route: 'customers',
                permission: ['customer.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.ownerships',
                icon: ScrollText,
                route: 'ownerships',
                permission: ['ownership.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.occupancies',
                icon: DoorOpen,
                route: 'occupancies',
                permission: ['occupancy.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.meters',
                icon: Gauge,
                route: 'meters',
                permission: ['meter.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.reading_round',
                icon: Camera,
                route: 'reading-round',
                takesReadings: true,
                needsOrganization: true,
            },
            {
                label: 'navigation.readings',
                icon: Activity,
                route: 'readings',
                permission: ['reading.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.reconciliation',
                icon: ArrowLeftRight,
                route: 'reconciliation',
                permission: ['reconciliation.view'],
                needsOrganization: true,
            },
        ],
    },
    {
        label: 'navigation.billing',
        icon: Wallet,
        feature: 'module.billing',
        items: [
            {
                label: 'navigation.supply',
                icon: Flame,
                route: 'gas-supply',
                feature: 'module.gas_supply',
                permission: ['gas_supply.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.supply_changes',
                icon: Replace,
                route: 'supply-changes',
                permission: ['gas_supply.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.tariffs',
                icon: Tag,
                route: 'tariffs',
                permission: ['tariff.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.cycles',
                icon: CalendarRange,
                route: 'billing-cycles',
                permission: ['billing.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.invoices',
                icon: FileText,
                route: 'customer-invoices',
                permission: ['billing.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.payments',
                icon: CreditCard,
                route: 'payments',
                permission: ['billing.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.ledger',
                icon: BookOpen,
                route: 'ledger',
                permission: ['ledger.close'],
                needsOrganization: true,
            },
            {
                label: 'navigation.disputes',
                icon: Flag,
                route: 'disputes',
                permission: ['billing.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.installations',
                icon: Hammer,
                route: 'installations',
                permission: ['billing.view'],
                needsOrganization: true,
            },
        ],
    },
    {
        label: 'navigation.customer_experience',
        icon: HeartHandshake,
        items: [
            {
                label: 'navigation.portal',
                icon: Globe,
                feature: 'portal.guest_magic_link',
            },
            {
                label: 'navigation.customer_messages',
                icon: Bell,
                route: 'customer-messages',
                permission: ['billing.view'],
                needsOrganization: true,
            },
        ],
    },
    {
        label: 'navigation.insights',
        icon: ChartColumn,
        items: [
            {
                label: 'navigation.reports',
                icon: FileChartColumn,
                route: 'reports',
                permission: ['billing.view'],
                needsOrganization: true,
            },
            { label: 'navigation.integrations', icon: Plug },
            {
                label: 'navigation.audit',
                icon: History,
                route: 'history',
                permission: ['audit.view'],
                needsOrganization: true,
            },
            {
                label: 'navigation.recycle_bin',
                icon: Trash2,
                route: 'recycle-bin',
                permission: ['recycle_bin.view'],
            },
            {
                label: 'navigation.settings',
                icon: Settings,
                route: 'settings',
                permission: ['organization.view'],
            },
        ],
    },
] as const;

export interface SearchEntry {
    label:
        | (typeof navigation)[number]['items'][number]['label']
        | typeof dashboardNavigationItem.label
        | 'profile.title';
    route?: string;
    group?: (typeof navigation)[number]['label'];
    // The codes that open it (any one) and its plan feature; see useCan().
    permission?: readonly string[];
    feature?: string;
    needsOrganization?: boolean;
    takesReadings?: boolean;
}

export const searchableNavigation: readonly SearchEntry[] = [
    dashboardNavigationItem,
    ...navigation.flatMap((group) =>
        group.items.map((item) => ({
            ...item,
            group: group.label,
            // An item's own feature, else its group's.
            feature:
                ('feature' in item ? item.feature : undefined) ??
                ('feature' in group ? group.feature : undefined),
        })),
    ),
    { label: 'profile.title', route: 'account-profile' },
];
