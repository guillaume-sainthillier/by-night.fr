import { connectListener } from '@silarhi/app-js/testing'
import { afterEach, describe, expect, test, vi } from 'vitest'
import print from '@/js/listeners/print'
import { fake } from '@/js/test/fake'

type Handler = (event: { preventDefault: () => void }) => void

describe('print listener', () => {
    afterEach(() => {
        vi.unstubAllGlobals()
    })

    test('a click prints the page, until disconnected', () => {
        const printPage = vi.fn()
        vi.stubGlobal('window', { print: printPage })
        const handlers: Record<string, Handler | undefined> = {}
        const button = {
            addEventListener: vi.fn((type: string, handler: Handler) => {
                handlers[type] = handler
            }),
            removeEventListener: vi.fn(),
        }

        const cleanup = connectListener(print, fake<HTMLButtonElement>(button))
        const preventDefault = vi.fn()
        handlers.click?.({ preventDefault })

        expect(preventDefault).toHaveBeenCalled()
        expect(printPage).toHaveBeenCalledOnce()
        cleanup()
        expect(button.removeEventListener).toHaveBeenCalledWith('click', handlers.click, undefined)
    })
})
