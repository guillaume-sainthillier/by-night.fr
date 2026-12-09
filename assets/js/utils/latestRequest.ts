/** Sends a request that `signal` aborts */
type Send<T> = (signal: AbortSignal) => Promise<T>

export interface LatestRequest<T> {
    /** The answer of the request `send` sends, or of the latest request if another one replaces it */
    run: (send: Send<T>) => Promise<T>
    /** Aborts the latest request, which then rejects with its `AbortError` */
    abort: () => void
}

/**
 * Runs an autocomplete's search requests one at a time: a new request aborts the previous one, and a replaced request
 * settles with the answer of the request that replaced it.
 *
 * autocomplete-core's `finally` of a query sets the status back to idle and clears the stall timer it shares with
 * every query: a replaced request settling on its own would end the loading state of the newest query.
 */
export function createLatestRequest<T>(): LatestRequest<T> {
    let latest: { promise: Promise<T>; controller: AbortController } | null = null

    const settle = (promise: Promise<T>): Promise<T> =>
        promise.catch((error: unknown) => {
            if (latest && latest.promise !== promise) {
                return settle(latest.promise)
            }

            throw error
        })

    return {
        run(send) {
            latest?.controller.abort()
            const controller = new AbortController()
            const promise = send(controller.signal)
            latest = { promise, controller }

            return settle(promise)
        },
        abort() {
            latest?.controller.abort()
        },
    }
}
