import * as http from '@silarhi/app-js/http'

export { errorBody, violationsOf } from '@silarhi/app-js/http'

/** Dispatched on `document` when a request answers that the member must log in again (relogin.ts offers it) */
export const LOGIN_NEEDED_EVENT = 'app:login-needed'

/**
 * Whether a request failed because the member's login is gone (an expired session, a logout in another tab): the 401
 * of App\Security\LoginNeededListener.
 */
export function isLoginNeeded(error: unknown): boolean {
    return 401 === http.statusOf(error) && true === http.errorBody<{ loginNeeded: boolean }>(error)?.loginNeeded
}

/** The request's answer; a failure because the login is gone is told to the page before its caller sees it */
async function watchLogin<T>(request: Promise<T>): Promise<T> {
    try {
        return await request
    } catch (error) {
        if (isLoginNeeded(error)) {
            document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))
        }

        throw error
    }
}

// The requests of the scripts: those of @silarhi/app-js/http, whose failures they read with getFailureMessage()

export function request(...args: Parameters<typeof http.request>): Promise<Response> {
    return watchLogin(http.request(...args))
}

export function getHtml(...args: Parameters<typeof http.getHtml>): Promise<string> {
    return watchLogin(http.getHtml(...args))
}

export function sendJson<T = unknown>(...args: Parameters<typeof http.sendJson>): Promise<T | null> {
    return watchLogin(http.sendJson<T>(...args))
}

export function postForm<T = unknown>(...args: Parameters<typeof http.postForm>): Promise<T | null> {
    return watchLogin(http.postForm<T>(...args))
}

/** What a reverse proxy answers while the app is down or restarting (a deploy, a crash) */
const UNAVAILABLE_STATUSES = [502, 503, 504]

/**
 * What failed, then why ("La suite n'a pas pu être chargée. La connexion au serveur a échoué…"), for a toast.
 */
export function failureMessage(what: string, error: unknown): string {
    return `${what} ${getFailureMessage(error)}`
}

/**
 * Why a request of `@silarhi/app-js/http` failed, for the member: no answer at all (`fetch()`'s `TypeError`), the app
 * down behind its proxy, or the meaning of its error status. The caller says what failed, this says why.
 */
export function getFailureMessage(error: unknown): string {
    if (!(error instanceof http.HttpError)) {
        return error instanceof TypeError
            ? 'La connexion au serveur a échoué : vérifiez votre réseau, puis réessayez.'
            : 'Une erreur est survenue, veuillez réessayer plus tard.'
    }

    const { status } = error
    if (401 === status) {
        return 'Votre session a expiré : reconnectez-vous, puis réessayez.'
    }
    if (UNAVAILABLE_STATUSES.includes(status)) {
        return 'Le site est momentanément indisponible, réessayez dans un instant.'
    }
    if (403 === status) {
        return "Vous n'avez pas le droit de faire cela."
    }
    if (404 === status || 410 === status) {
        return "Ce que vous demandez n'existe plus."
    }
    if (413 === status) {
        return 'Les données envoyées sont trop volumineuses.'
    }
    if (429 === status) {
        return 'Trop de demandes en peu de temps : patientez une minute, puis réessayez.'
    }

    return 'Une erreur est survenue, veuillez réessayer plus tard.'
}

/** Whether a request failed because it was aborted (`AbortController.abort()`): no failure to report */
export function isAbortError(error: unknown): boolean {
    return error instanceof DOMException && 'AbortError' === error.name
}
