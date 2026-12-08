// The kinds of organization (organizations.organization_type), each with
// its label at organizations.type.<code>.
export const organizationTypes = [
    'gas_vendor',
    'building_owner',
    'management',
    'operator',
    'other',
] as const;

export type OrganizationType = (typeof organizationTypes)[number];
