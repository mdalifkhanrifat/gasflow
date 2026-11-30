<script setup lang="ts">
import {
    CirclePause,
    CirclePlay,
    KeyRound,
    Send,
    UserCog,
    UserX,
} from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import RolesDialog from '@/components/app/forms/RolesDialog.vue';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useAuth } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { roleLabel } from '@/lib/roles';
import { serverTableSource } from '@/lib/tableQuery';
import TwoFactorResetDialog from './TwoFactorResetDialog.vue';

interface Member {
    id: number;
    status: string;
    joined_at: string | null;
    invited_at: string | null;
    roles: string[];
    user: { id: string; name: string; email: string };
}

// Users & Roles: the members of the request's organization. An admin
// invites by email (with one role), changes roles, suspends, restores or
// revokes, and sends a new invitation link; never on their own membership.
const { t } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { currentUser } = useAuth();
const listing = useTemplateRef('listing');
const rolesDialog = useTemplateRef('rolesDialog');
const confirm = useTemplateRef('confirm');
const resetDialog = useTemplateRef('resetDialog');
const organizationRoles = ref<string[]>([]);

watchEffect(() => {
    document.title = t('navigation.users') + ' - GasFlow';
});

onMounted(async () => {
    if (!can('role.view')) {
        return;
    }
    const payload = (await readJson('/api/v1/roles?scope=organization')) as {
        data: { code: string }[];
    };
    organizationRoles.value = payload.data.map((role) => role.code);
});

const source = serverTableSource(
    '/api/v1/tenancy/memberships',
    (item) => item as Member,
);

const columns = computed<TableColumn<Member>[]>(() => [
    {
        key: 'name',
        label: t('users.name'),
        value: (row) => row.user.name,
        sortable: true,
    },
    { key: 'email', label: t('users.email'), value: (row) => row.user.email },
    {
        key: 'roles',
        label: t('users.roles'),
        value: (row) => row.roles.map((code) => roleLabel(t, code)).join(', '),
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'organization_memberships',
    },
    {
        key: 'joined_at',
        label: t('users.joined'),
        value: (row) => row.joined_at ?? '',
        type: 'date',
        sortable: true,
    },
]);

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('membership.invite')
        ? {
              label: t('users.invite'),
              description: t('users.invite_description'),
              fields: [
                  { name: 'email', label: t('users.email'), type: 'email' },
                  { name: 'name', label: t('users.name'), optional: true },
                  ...(can('membership.assign_role') &&
                  organizationRoles.value.length
                      ? [
                            {
                                name: 'role',
                                label: t('users.role'),
                                defaultValue: 'organization.vendor_staff',
                                options: organizationRoles.value.map(
                                    (code) => ({
                                        value: code,
                                        label: roleLabel(t, code),
                                    }),
                                ),
                            },
                        ]
                      : []),
              ],
              save: async ({ role, ...values }) => {
                  await writeJson(
                      '/api/v1/tenancy/memberships',
                      { ...values, roles: role ? [role] : [] },
                      'POST',
                  );
              },
          }
        : undefined,
);

function isOwn(row: Member): boolean {
    return row.user.id === currentUser.value?.user.id;
}

async function run(
    action: () => Promise<unknown>,
    message: string,
): Promise<void> {
    try {
        await action();
        notify(message);
        await listing.value?.reload();
    } catch {
        notify(t('module.save_failed'), 'danger');
    }
}

async function changeStatus(
    row: Member,
    status: 'active' | 'suspended' | 'revoked',
): Promise<void> {
    if (status !== 'active') {
        const confirmed = await confirm.value?.ask({
            title: t(`users.${status}_title`),
            message: t(`users.${status}_message`).replace(
                '{name}',
                row.user.name,
            ),
            confirm: t(`users.${status}`),
            danger: true,
        });
        if (!confirmed) {
            return;
        }
    }
    await run(
        () => writeJson(`/api/v1/tenancy/memberships/${row.id}`, { status }),
        t('module.saved'),
    );
}

function resend(row: Member): Promise<void> {
    return run(
        () =>
            writeJson(
                `/api/v1/tenancy/memberships/${row.id}/invitation`,
                {},
                'POST',
            ),
        t('users.invitation_sent'),
    );
}

function editRoles(row: Member): void {
    rolesDialog.value?.open({
        id: row.id,
        name: row.user.name,
        roles: row.roles,
    });
}

async function rolesSaved(): Promise<void> {
    notify(t('module.saved'));
    await listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="members.csv"
        :title="t('navigation.users')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :row-label="(row) => row.user.name"
        :create-record="createRecord"
    >
        <template #row-actions="{ row }">
            <template v-if="!isOwn(row)">
                <button
                    v-if="can('platform.two_factor_reset')"
                    type="button"
                    class="table-action"
                    :title="t('users.reset_two_factor')"
                    :aria-label="
                        t('users.reset_two_factor') + ': ' + row.user.name
                    "
                    @click="
                        resetDialog?.open({
                            id: row.user.id,
                            name: row.user.name,
                        })
                    "
                >
                    <KeyRound />
                </button>
                <button
                    v-if="
                        can('membership.assign_role') &&
                        row.status !== 'revoked'
                    "
                    type="button"
                    class="table-action"
                    :title="t('users.roles_title')"
                    :aria-label="t('users.roles_title') + ': ' + row.user.name"
                    @click="editRoles(row)"
                >
                    <UserCog />
                </button>
                <button
                    v-if="can('membership.invite') && row.status === 'invited'"
                    type="button"
                    class="table-action"
                    :title="t('users.resend')"
                    :aria-label="t('users.resend') + ': ' + row.user.name"
                    @click="resend(row)"
                >
                    <Send />
                </button>
                <button
                    v-if="can('membership.update') && row.status === 'active'"
                    type="button"
                    class="table-action"
                    :title="t('users.suspended')"
                    :aria-label="t('users.suspended') + ': ' + row.user.name"
                    @click="changeStatus(row, 'suspended')"
                >
                    <CirclePause />
                </button>
                <button
                    v-if="
                        can('membership.update') && row.status === 'suspended'
                    "
                    type="button"
                    class="table-action"
                    :title="t('users.restore')"
                    :aria-label="t('users.restore') + ': ' + row.user.name"
                    @click="changeStatus(row, 'active')"
                >
                    <CirclePlay />
                </button>
                <button
                    v-if="can('membership.update') && row.status !== 'revoked'"
                    type="button"
                    class="table-action hover:text-danger"
                    :title="t('users.revoked')"
                    :aria-label="t('users.revoked') + ': ' + row.user.name"
                    @click="changeStatus(row, 'revoked')"
                >
                    <UserX />
                </button>
            </template>
        </template>
    </ModuleListing>
    <RolesDialog
        ref="rolesDialog"
        title-id="member-roles-title"
        :roles="organizationRoles"
        :url="(id) => `/api/v1/tenancy/memberships/${id}/roles`"
        @saved="rolesSaved"
    />
    <ConfirmDialog ref="confirm" title-id="member-confirm-title" />
    <TwoFactorResetDialog ref="resetDialog" @done="listing?.reload()" />
</template>
