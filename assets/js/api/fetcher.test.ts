/**
 * Tests for the fetch of the generated API client
 * Run: pnpm test
 */

import { HttpError, statusOf, violationsOf } from '@silarhi/app-js/http'
import { afterEach, describe, expect, test, vi } from 'vitest'
import { fetcher } from '@/js/api/fetcher'

const answer = (response: Response) => {
    const fetch = vi.fn(async (_url: string, _init: RequestInit) => response)
    vi.stubGlobal('fetch', fetch)

    return fetch
}

const json = (body: unknown, status = 200, type = 'application/json') =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': type } })

afterEach(() => {
    vi.unstubAllGlobals()
})

describe('API client fetcher', () => {
    test('asks for plain JSON in an AJAX request, and resolves to the body', async () => {
        const fetch = answer(json([{ slug: 'toulouse' }]))

        expect(await fetcher('/api/cities?q=tou', { method: 'GET' })).toEqual([{ slug: 'toulouse' }])
        const headers = new Headers(fetch.mock.calls[0][1].headers)
        expect(headers.get('Accept')).toBe('application/json')
        expect(headers.get('X-Requested-With')).toBe('XMLHttpRequest')
    })

    test('rejects an answer outside 2xx with its JSON body', async () => {
        const violations = [{ path: 'message', message: 'Trop court' }]
        answer(json({ violations }, 422, 'application/problem+json'))

        const error = await fetcher('/api/feedback', { method: 'POST' }).catch((e: unknown) => e)

        expect(error).toBeInstanceOf(HttpError)
        expect(statusOf(error)).toBe(422)
        expect(violationsOf(error)).toEqual(violations)
    })

    // The login page a lapsed session is redirected to
    test('resolves to undefined for an answer that is no JSON', async () => {
        answer(new Response('<html></html>', { status: 200, headers: { 'Content-Type': 'text/html' } }))

        expect(await fetcher('/api/feedback', { method: 'POST' })).toBeUndefined()
    })
})
