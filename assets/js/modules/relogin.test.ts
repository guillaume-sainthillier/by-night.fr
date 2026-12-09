/**
 * Tests for the relogin module
 * Run: pnpm test
 */

import type { App, ModuleContext } from '@silarhi/app-js'
import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest'
import relogin, { getReloginUrl } from '@/js/modules/relogin'
import { fake } from '@/js/test/fake'
import { LOGIN_NEEDED_EVENT } from '@/js/utils/http'

const PAGE = 'https://by-night.test/toulouse/soiree/concert--42'

// The Node environment has no DOM: the document only dispatches events to the module's handlers, the window records
// what the module does with the tabs
const createDocument = () => {
    const handlers: Record<string, (() => void)[]> = {}

    return {
        addEventListener: (type: string, handler: () => void) => {
            handlers[type] = [...(handlers[type] ?? []), handler]
        },
        dispatchEvent: (event: Event) => {
            for (const handler of handlers[event.type] ?? []) {
                handler()
            }
            return true
        },
    }
}

const start = (href = PAGE, opener: object | null = null) => {
    const document = createDocument()
    const tab = { focus: vi.fn() }
    const window = {
        location: { href },
        history: { replaceState: vi.fn() },
        opener,
        open: vi.fn(() => tab),
        close: vi.fn(),
    }
    vi.stubGlobal('document', document)
    vi.stubGlobal('window', window)

    const modalManager = { createConfirm: vi.fn(async (): Promise<true | undefined> => true), hideModals: vi.fn() }
    const toastManager = { createToast: vi.fn() }
    const services: Record<string, object> = { modalManager, toastManager }
    relogin(fake<ModuleContext>({ app: fake<App>({ get: (name: string) => services[name] }) }))

    return { document, window, tab, modalManager, toastManager }
}

beforeEach(() => {
    vi.useFakeTimers()
})

afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
})

describe('getReloginUrl', () => {
    test('leads back to the page, marked, without its fragment', () => {
        const url = new URL(getReloginUrl({ href: `${PAGE}?page=2#participer` }), PAGE)

        expect(url.pathname).toBe('/login')
        expect(url.searchParams.get('_target_path')).toBe('/toulouse/soiree/concert--42?page=2&fromRelogin=1')
    })
})

describe('relogin module', () => {
    test('offers once to log in again in a new tab, whatever the requests that said the login is gone', async () => {
        const { document, window, tab, modalManager } = start()

        document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))
        document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))
        await vi.runAllTimersAsync()

        expect(modalManager.createConfirm).toHaveBeenCalledOnce()
        expect(window.open).toHaveBeenCalledExactlyOnceWith(getReloginUrl({ href: PAGE }), '_blank')
        expect(tab.focus).toHaveBeenCalled()
    })

    test('opens nothing when the member declines, and offers again on the next request', async () => {
        const { document, window, modalManager } = start()
        modalManager.createConfirm.mockResolvedValue(undefined)

        document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))
        await vi.runAllTimersAsync()
        document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))
        await vi.runAllTimersAsync()

        expect(window.open).not.toHaveBeenCalled()
        expect(modalManager.createConfirm).toHaveBeenCalledTimes(2)
    })

    test('waits for the error toast of the request, which would replace the prompt', () => {
        const { document, modalManager } = start()

        document.dispatchEvent(new Event(LOGIN_NEEDED_EVENT))

        expect(modalManager.createConfirm).not.toHaveBeenCalled()
    })

    test('tells the page once the member logged in again in the other tab', () => {
        const { document, modalManager, toastManager } = start()

        document.dispatchEvent(new Event('app:relogged'))

        expect(modalManager.hideModals).toHaveBeenCalled()
        expect(toastManager.createToast).toHaveBeenCalledWith('success', expect.any(String))
    })

    test('the relogin tab tells the page that opened it, and closes', () => {
        const opener = { closed: false, document: { dispatchEvent: vi.fn() } }
        const { window } = start(`${PAGE}?page=2&fromRelogin=1`, opener)

        expect(opener.document.dispatchEvent.mock.calls.map(([event]) => event.type)).toEqual(['app:relogged'])
        expect(window.close).toHaveBeenCalled()
        expect(window.history.replaceState).toHaveBeenCalledWith(null, '', new URL(`${PAGE}?page=2`))
    })

    test.each([
        ['without the page that opened it', null],
        ['once the page that opened it is closed', { closed: true }],
        [
            'once the page that opened it left the site',
            {
                closed: false,
                get document(): never {
                    throw new DOMException('Blocked a frame', 'SecurityError')
                },
            },
        ],
    ])('the relogin tab stays %s, without its mark', (_label, opener) => {
        const { window } = start(`${PAGE}?fromRelogin=1`, opener)

        expect(window.close).not.toHaveBeenCalled()
        expect(window.history.replaceState).toHaveBeenCalledWith(null, '', new URL(PAGE))
    })
})
