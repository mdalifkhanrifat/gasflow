// The platform's organization directory (D73-4) as the API gives it:
// GET /api/v1/platform/organizations (rows and the whole directory's
// summary) and GET /api/v1/platform/organizations/{id}/buildings.
export interface DirectoryOrganization {
    id: string;
    code: string;
    name: string;
    organization_type: string;
    status: string;
    member_count: number;
    building_count: number;
    created_at: string;
}

export interface DirectorySummary {
    organizations: number;
    // Organization status code => how many.
    statuses: Record<string, number>;
    members: number;
    buildings: number;
}

export interface DirectoryBuilding {
    id: string;
    code: string;
    name: string;
    city: string | null;
    status: string;
    created_at: string;
    subscription: {
        status: string;
        plan: { code: string; name: string; version_no: number };
        billing_interval: 'monthly' | 'yearly';
        starts_at: string;
        current_period_end: string | null;
    } | null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

// The summary beside a directory page, or null when the answer has none.
export function readDirectorySummary(
    payload: unknown,
): DirectorySummary | null {
    if (!isRecord(payload) || !isRecord(payload.summary)) {
        return null;
    }
    const summary = payload.summary;
    return {
        organizations: Number(summary.organizations ?? 0),
        statuses: isRecord(summary.statuses)
            ? Object.fromEntries(
                  Object.entries(summary.statuses).map(([code, count]) => [
                      code,
                      Number(count),
                  ]),
              )
            : {},
        members: Number(summary.members ?? 0),
        buildings: Number(summary.buildings ?? 0),
    };
}
