/**
 * Tests for the image-field listener
 * Run: pnpm test
 */

import { connectListener } from '@silarhi/app-js/testing'
import { describe, expect, test, vi } from 'vitest'
import imageField, { pickedStatus } from '@/js/listeners/image-field'
import { fake } from '@/js/test/fake'

type Handler = () => void

/**
 * An image field with a current image the member may delete: its file input, status, "Annuler" and delete toggle.
 */
const connect = () => {
    const handlers: Record<string, Handler[]> = {}
    const on = (name: string, handler: Handler) => {
        handlers[name] = [...(handlers[name] ?? []), handler]
    }
    const input = {
        files: [] as { name: string; size: number }[],
        value: 'C:\\fakepath\\logo.png',
        focus: vi.fn(),
        addEventListener: on,
        removeEventListener: vi.fn(),
        dispatchEvent: (event: Event) => {
            if ('' === input.value) {
                input.files = []
            }
            for (const handler of handlers[event.type] ?? []) {
                handler()
            }
        },
    }
    const status = { textContent: ' PNG, JPG ou GIF ' }
    const reset = {
        addEventListener: (_: string, handler: Handler) => on('reset', handler),
        removeEventListener: vi.fn(),
    }
    const remove = { checked: true }
    const selectors: Record<string, object> = {
        'input[type="file"]': input,
        '[data-image-field-status]': status,
        '[data-image-field-reset]': reset,
        '[data-image-field-delete]': remove,
    }
    connectListener(imageField, fake<HTMLElement>({ querySelector: (selector: string) => selectors[selector] ?? null }))

    return {
        input,
        status,
        remove,
        pick: (file: { name: string; size: number }) => {
            input.files = [file]
            input.dispatchEvent(new Event('change'))
        },
        reset: () => handlers.reset?.forEach((handler) => handler()),
    }
}

describe('pickedStatus', () => {
    test('names the picked file and its weight, else gives the hint', () => {
        expect(pickedStatus({ name: 'logo.png', size: 14_221 }, 'PNG, JPG ou GIF')).toBe('logo.png · 14 Ko')
        expect(pickedStatus(undefined, 'PNG, JPG ou GIF')).toBe('PNG, JPG ou GIF')
    })
})

describe('image-field listener', () => {
    test('a picked file is named, and keeps the image from being deleted', () => {
        const { status, remove, pick } = connect()

        pick({ name: 'logo.png', size: 14_221 })

        expect(status.textContent).toBe('logo.png · 14 Ko')
        expect(remove.checked).toBe(false)
    })

    test('"Annuler" empties the field and gives the hint back', () => {
        const { input, status, pick, reset } = connect()
        pick({ name: 'logo.png', size: 14_221 })

        reset()

        expect(input.value).toBe('')
        expect(input.files).toEqual([])
        expect(status.textContent).toBe('PNG, JPG ou GIF')
        expect(input.focus).toHaveBeenCalled()
    })
})
