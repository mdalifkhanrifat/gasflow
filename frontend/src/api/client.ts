// A response outside 2xx. `payload` is the JSON body when there is one.
// `reason` tells answers with the same status apart: 423 means a locked
// license without a reason and a needed password confirmation with
// `password_confirmation_required`; 403 `two_factor_required` asks a required
// admin to turn on two-factor sign-in.
export class ApiError extends Error {
    readonly reason: string | null;

    constructor(
        readonly status: number,
        readonly payload: unknown,
    ) {
        super(`Request failed with HTTP ${status}`);
        this.name = 'ApiError';
        this.reason =
            typeof payload === 'object' &&
            payload !== null &&
            'reason' in payload &&
            typeof payload.reason === 'string'
                ? payload.reason
                : null;
    }
}

// Laravel's 422: { message, errors: { field: [messages] } }.
export class ApiValidationError extends ApiError {
    constructor(
        payload: unknown,
        readonly errors: Readonly<Record<string, readonly string[]>>,
    ) {
        super(422, payload);
        this.name = 'ApiValidationError';
    }

    // The first message, for an action without a form to show it on.
    get firstMessage(): string | null {
        return Object.values(this.errors).flat()[0] ?? null;
    }
}

function fieldErrors(payload: unknown): Record<string, string[]> {
    if (
        typeof payload !== 'object' ||
        payload === null ||
        !('errors' in payload) ||
        typeof payload.errors !== 'object' ||
        payload.errors === null
    ) {
        return {};
    }

    return Object.fromEntries(
        Object.entries(payload.errors).map(([field, messages]) => [
            field,
            Array.isArray(messages)
                ? messages.filter((message) => typeof message === 'string')
                : [],
        ]),
    );
}

type FailureListener = (error: ApiError) => void;

const failureListeners = new Set<FailureListener>();
let deviceId: string | null = null;

// The app shell reacts to failures every page shares (sign-in ended,
// two-factor required, license locked) in one place: useAuth listens here.
export function onApiFailure(listener: FailureListener): () => void {
    failureListeners.add(listener);
    return () => failureListeners.delete(listener);
}

// The installation's device id, sent as X-Device-Id so a sign-in belongs to
// its registered device (design 04).
export function useDeviceId(id: string | null): void {
    deviceId = id;
}

async function request(
    path: string,
    options: RequestInit = {},
): Promise<Response> {
    const headers = new Headers(options.headers);
    headers.set('Accept', 'application/json');
    if (deviceId) {
        headers.set('X-Device-Id', deviceId);
    }
    const response = await fetch(path, {
        ...options,
        headers,
        credentials: 'same-origin',
    });
    if (!response.ok) {
        const payload: unknown = await response.json().catch(() => null);
        const error =
            response.status === 422
                ? new ApiValidationError(payload, fieldErrors(payload))
                : new ApiError(response.status, payload);
        failureListeners.forEach((listener) => listener(error));
        throw error;
    }
    return response;
}

export async function readJson(path: string): Promise<unknown> {
    const response = await request(path);
    return await response.json();
}

// `data` is sent as JSON, or as it is when it is FormData (a file).
// Laravel answers 419 when the CSRF token belongs to an ended session; one
// fresh token and one retry, then the failure stands.
export async function writeJson(
    path: string,
    data: object,
    method: 'POST' | 'PUT' | 'PATCH' | 'DELETE' = 'PUT',
): Promise<unknown> {
    try {
        return await sendJson(path, data, method);
    } catch (error) {
        if (error instanceof ApiError && error.status === 419) {
            return await sendJson(path, data, method);
        }
        throw error;
    }
}

async function sendJson(
    path: string,
    data: object,
    method: 'POST' | 'PUT' | 'PATCH' | 'DELETE',
): Promise<unknown> {
    await request('/sanctum/csrf-cookie');
    const token = document.cookie
        .split('; ')
        .find((cookie) => cookie.startsWith('XSRF-TOKEN='));
    if (!token) {
        throw new Error('Missing CSRF token');
    }

    const isForm = data instanceof FormData;
    const response = await request(path, {
        method,
        headers: {
            // The browser writes the type of FormData, with its boundary.
            ...(isForm ? {} : { 'Content-Type': 'application/json' }),
            'X-XSRF-TOKEN': decodeURIComponent(
                token.slice('XSRF-TOKEN='.length),
            ),
        },
        body: isForm ? data : JSON.stringify(data),
    });
    return response.status === 204 ? null : await response.json();
}
