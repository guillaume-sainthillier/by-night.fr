import { HttpError } from '@silarhi/app-js/http'
import { describe, expect, test } from 'vitest'
import { getFailureMessage, isAbortError } from '@/js/utils/http'

describe('getFailureMessage', () => {
    test.each([
        ['no answer', new TypeError('Failed to fetch'), 'La connexion au serveur a échoué'],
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

describe('isAbortError', () => {
    test('tells an aborted request from a failed one', () => {
        const controller = new AbortController()
        controller.abort()

        expect(isAbortError(controller.signal.reason)).toBe(true)
        expect(isAbortError(new TypeError('Failed to fetch'))).toBe(false)
    })
})
