/**
 * Small JSON client for the map's background requests (Inertia handles page
 * visits). Sends Laravel's XSRF token and turns 422 responses into field errors.
 */
export class HttpError extends Error {
    constructor(
        public status: number,
        message: string,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }

    /** First message of every field, for showing next to inputs. */
    fieldErrors(): Record<string, string> {
        return Object.fromEntries(Object.entries(this.errors).map(([field, messages]) => [field, messages[0] ?? '']));
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

export async function request<T>(method: string, url: string, body?: unknown): Promise<T> {
    const isForm = body instanceof FormData;
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
            ...(body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}),
        },
        body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    });

    const data = response.headers.get('content-type')?.includes('application/json') ? await response.json() : null;

    if (!response.ok) {
        throw new HttpError(response.status, data?.message ?? response.statusText, data?.errors ?? {});
    }

    return data as T;
}

export const http = {
    get: <T>(url: string) => request<T>('GET', url),
    post: <T>(url: string, body?: unknown) => request<T>('POST', url, body),
    patch: <T>(url: string, body?: unknown) => request<T>('PATCH', url, body),
    put: <T>(url: string, body?: unknown) => request<T>('PUT', url, body),
    delete: <T>(url: string) => request<T>('DELETE', url),
};
