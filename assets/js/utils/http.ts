import { HttpError } from '@silarhi/app-js/http'

// The requests of the scripts, which read why they failed with getFailureMessage()
export { errorBody, getHtml, getJson, postForm, request, sendJson, violationsOf } from '@silarhi/app-js/http'

/** What a reverse proxy answers while the app is down or restarting (a deploy, a crash) */
const UNAVAILABLE_STATUSES = [502, 503, 504]

/**
 * Why a request of `@silarhi/app-js/http` failed, for the member: no answer at all (`fetch()`'s `TypeError`), the app
 * down behind its proxy, or the meaning of its error status. The caller says what failed, this says why.
 */
export function getFailureMessage(error: unknown): string {
    if (!(error instanceof HttpError)) {
        return error instanceof TypeError
            ? 'La connexion au serveur a échoué : vérifiez votre réseau, puis réessayez.'
            : 'Une erreur est survenue, veuillez réessayer plus tard.'
    }

    const { status } = error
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
