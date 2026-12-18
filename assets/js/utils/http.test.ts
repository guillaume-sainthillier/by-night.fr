import { HttpError } from '@silarhi/app-js/http'
import { afterEach, describe, expect, test, vi } from 'vitest'
import {
    failureMessage,
    getFailureMessage,
    isAbortError,
    isLoginNeeded,
    LOGIN_NEEDED_EVENT,
    sendJson,
} from '@/js/utils/http'

// What the request fails with
const { api } = vi.hoisted(() => ({ api: { failure: new Error('none') as Error } }))

vi.mock('@silarhi/app-js/http', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@silarhi/app-js/http')>()),
    sendJson: async () => {
        throw api.failure
    },
}))

/** LoginNeededListener's answer */
const loginNeeded = () => new HttpError(401, { loginNeeded: true })

afterEach(() => {
    vi.unstubAllGlobals()
})

describe('getFailureMessage', () => {
    test.each([
        ['no answer', new TypeError('Failed to fetch'), 'La connexion au serveur a échoué'],
        ['the login gone', loginNeeded(), 'Votre session a expiré : reconnectez-vous, puis réessayez.'],
        ['the app down behind its proxy', new HttpError(502, ''), 'Le site est momentanément indisponible'],
        ['a deploy', new HttpError(503, ''), 'Le site est momentanément indisponible'],
        ['a refusal', new HttpError(403, undefined), "Vous n'avez pas le droit de faire cela."],
        ['something gone', new HttpError(410, undefined), "Ce que vous demandez n'existe plus."],
        ['too many requests', new HttpError(429, undefined), 'Trop de demandes en peu de temps'],
        ['a server error', new HttpError(500, ''), 'Une erreur est survenue, veuillez réessayer plus tard.'],
        ['an answer that is not JSON', new SyntaxError('Unexpected token <'), 'Une erreur est survenue'],
    ])('tells why a request failed: %s', (_label, error, message) => {
        expect(getFailureMessage(error)).toContain(message)
    })
})

describe('failureMessage', () => {
    test('says what failed, then why', () => {
        expect(failureMessage("La suite n'a pas pu être chargée.", new TypeError('Failed to fetch'))).toBe(
            "La suite n'a pas pu être chargée. La connexion au serveur a échoué : vérifiez votre réseau, puis réessayez."
        )
    })
})

describe('isAbortError', () => {
    test('tells an aborted request from a failed one', () => {
        const controller = new AbortController()
        controller.abort()

        expect(isAbortError(controller.signal.reason)).toBe(true)
        expect(isAbortError(new TypeError('Failed to fetch'))).toBe(false)
    })
})

describe('isLoginNeeded', () => {
    test('tells the login gone from another 401, such as a passkey refused', () => {
        expect(isLoginNeeded(loginNeeded())).toBe(true)
        expect(isLoginNeeded(new HttpError(401, { status: 'error' }))).toBe(false)
        expect(isLoginNeeded(new HttpError(403, { loginNeeded: true }))).toBe(false)
    })
})

describe('the requests', () => {
    const watchEvents = () => {
        const dispatchEvent = vi.fn((_event: Event) => true)
        vi.stubGlobal('document', { dispatchEvent })

        return () => dispatchEvent.mock.calls.map(([event]) => event.type)
    }

    test('tell the page the login is gone, then fail as they would', async () => {
        const dispatched = watchEvents()
        api.failure = loginNeeded()

        await expect(sendJson('PUT', '/api/events/42/participation', { going: true })).rejects.toBe(api.failure)

        expect(dispatched()).toEqual([LOGIN_NEEDED_EVENT])
    })

    test('tell the page nothing of another failure', async () => {
        const dispatched = watchEvents()
        api.failure = new HttpError(500, '')

        await expect(sendJson('PUT', '/api/events/42/participation', { going: true })).rejects.toBe(api.failure)

        expect(dispatched()).toEqual([])
    })
})
