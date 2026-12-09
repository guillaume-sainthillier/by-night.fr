/**
 * Tests for the autocomplete service
 * Run: pnpm test
 */

import { HttpError } from '@silarhi/app-js/http'
import type AutoComplete from '@tarekraafat/autocomplete.js'
import { afterEach, beforeEach, describe, expect, type Mock, test, vi } from 'vitest'
import { type AutocompleteRecord, create } from '@/js/services/ui/AutocompleteService'
import { fake } from '@/js/test/fake'

type Config = ConstructorParameters<typeof AutoComplete>[0]

// The library needs a DOM: its constructor is mocked to capture the configuration it gets. The API answers what the
// test sets: a list, or an error the request fails with
const { autoComplete, api } = vi.hoisted(() => ({
    autoComplete: vi.fn(function (this: { config: Config; input: { value: string } }, config: Config) {
        this.config = config
        this.input = { value: '' }
    }),
    api: { answer: [] as AutocompleteRecord[] | Error | Promise<AutocompleteRecord[]> },
}))

vi.mock('@tarekraafat/autocomplete.js', () => ({ default: autoComplete }))

/** Searches `query` as the library does: the API's answer, then the list it renders when nothing matched */
async function search(query: string): Promise<{ className: string; textContent: string } | undefined> {
    const { config } = autoComplete.mock.instances[0]
    const src = config.data?.src
    return render(query, typeof src === 'function' ? await src(query) : [])
}

function render(query: string, results: unknown[]): { className: string; textContent: string } | undefined {
    const { config } = autoComplete.mock.instances[0]
    const items: { className: string; textContent: string }[] = []
    config.resultsList?.element?.(
        fake<HTMLUListElement>({ appendChild: (item: { className: string; textContent: string }) => items.push(item) }),
        fake({ query, matches: results, results })
    )

    return items[0]
}

function select(value: unknown) {
    const { config } = autoComplete.mock.instances[0]
    config.events?.input?.selection?.(
        fake<CustomEvent<{ selection: { index: number; value: unknown } }>>({
            detail: { selection: { index: 0, value } },
        })
    )
}

describe('AutocompleteService', () => {
    const element = { setAttribute: vi.fn(), addEventListener: vi.fn() }
    const valueInput = { value: '' }
    let onSelection: Mock<(selection: object) => void>

    beforeEach(() => {
        vi.stubGlobal('document', {
            createElement: () => ({ className: '', textContent: '', setAttribute: vi.fn() }),
        })
        api.answer = []
        autoComplete.mockClear()
        valueInput.value = ''
        onSelection = vi.fn()
        create({
            element: fake<HTMLInputElement>(element),
            valueInput: fake<HTMLInputElement>(valueInput),
            // The request of the API client: what the test set, or the error it fails with
            search: async () => {
                if (api.answer instanceof Error) {
                    throw api.answer
                }
                return api.answer
            },
            onSelection,
        })
    })

    test('fills both inputs with the selected result', () => {
        select({ name: 'Toulouse', slug: 'toulouse' })

        expect(autoComplete.mock.instances[0].input.value).toBe('Toulouse')
        expect(valueInput.value).toBe('toulouse')
        expect(onSelection).toHaveBeenCalledExactlyOnceWith({ name: 'Toulouse', slug: 'toulouse' })
    })

    // The "no result" and error messages are list items too: the library selects them as an empty result
    test('ignores the selection of the no result message', () => {
        expect(() => select(undefined)).not.toThrow()

        expect(valueInput.value).toBe('')
        expect(onSelection).not.toHaveBeenCalled()
    })

    test('says why the request failed in place of the results', async () => {
        api.answer = new HttpError(503, undefined)

        const message = await search('toul')

        expect(message?.className).toBe('no_result error')
        expect(message?.textContent).toBe('Le site est momentanément indisponible, réessayez dans un instant.')
    })

    test('says there is no result for a text whose search was sent before an earlier one failed', async () => {
        const { config } = autoComplete.mock.instances[0]
        const src = config.data?.src
        if (typeof src !== 'function') {
            throw new Error('No source')
        }
        let fail: (error: Error) => void = () => {}
        api.answer = new Promise((_resolve, reject) => {
            fail = reject
        })
        const earlier = src('toul')
        api.answer = []
        const later = await src('toulx')
        fail(new TypeError('Failed to fetch'))
        await earlier

        const message = render('toulx', later)

        expect(message?.className).toBe('no_result')
        expect(message?.textContent).toBe('Aucun résultat')
    })
})

afterEach(() => {
    vi.unstubAllGlobals()
})
