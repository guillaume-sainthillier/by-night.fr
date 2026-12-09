import { describe, expect, test } from 'vitest'
import { isAbortError } from '@/js/utils/http'
import { createLatestRequest } from '@/js/utils/latestRequest'

/** A request answering when the test says so, rejected with its signal's reason when aborted, as fetch() is */
function deferred<T>() {
    let answer: (value: T) => void = () => {}
    let signal: AbortSignal | null = null
    const send = (abortSignal: AbortSignal) => {
        signal = abortSignal
        return new Promise<T>((resolve, reject) => {
            answer = resolve
            abortSignal.addEventListener('abort', () => reject(abortSignal.reason))
        })
    }

    return { send, answer: (value: T) => answer(value), isAborted: () => signal?.aborted ?? false }
}

describe('createLatestRequest', () => {
    test('answers a request alone with its own answer', async () => {
        const searches = createLatestRequest<string>()
        const request = deferred<string>()

        const answer = searches.run(request.send)
        request.answer('concert')

        await expect(answer).resolves.toBe('concert')
    })

    test('aborts the request a new one replaces, which then waits for the answer of the new one', async () => {
        const searches = createLatestRequest<string>()
        const first = deferred<string>()
        const second = deferred<string>()
        const settled: string[] = []

        const replaced = searches.run(first.send).then((answer) => settled.push(`first: ${answer}`))
        const latest = searches.run(second.send).then((answer) => settled.push(`second: ${answer}`))
        expect(first.isAborted()).toBe(true)
        // The replaced request settles only once the newest one did: not before, which would end its loading state
        await Promise.resolve()
        expect(settled).toEqual([])

        second.answer('concert')
        await Promise.all([replaced, latest])

        expect(settled).toEqual(['second: concert', 'first: concert'])
    })

    test('rejects with an AbortError once the latest request is aborted', async () => {
        const searches = createLatestRequest<string>()
        const request = deferred<string>()

        const answer = searches.run(request.send)
        searches.abort()

        await expect(answer.catch(isAbortError)).resolves.toBe(true)
    })

    test('rejects a replaced request with the failure of the request that replaced it', async () => {
        const searches = createLatestRequest<string>()
        const failure = new TypeError('Failed to fetch')

        const replaced = searches.run(deferred<string>().send)
        const latest = searches.run(() => Promise.reject(failure))

        await expect(latest).rejects.toBe(failure)
        await expect(replaced).rejects.toBe(failure)
    })
})
