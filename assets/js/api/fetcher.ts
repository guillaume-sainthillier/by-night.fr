import { request } from '@/js/utils/http'

const isJson = (response: Response) => /[/+]json\b/.test(response.headers.get('Content-Type') ?? '')

/**
 * The fetch of the API client orval generates (assets/js/api/generated.ts): `request()` of `@/js/utils/http`, which
 * sends `X-Requested-With`, rejects an answer outside 2xx with an `HttpError` (`statusOf()`, `errorBody()`,
 * `violationsOf()` read it) and tells the page when the login is gone, asking for plain JSON. An answer that is not JSON (the login page a lapsed session leads
 * to) resolves to `undefined`, whatever its type says.
 */
export async function fetcher<T>(url: string, init: RequestInit = {}): Promise<T> {
    const headers = new Headers(init.headers)
    headers.set('Accept', 'application/json')
    const response = await request(url, { ...init, headers })

    return (isJson(response) ? await response.json() : undefined) as T
}
