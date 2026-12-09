import { HttpError } from '@silarhi/app-js/http'
import { describe, expect, it, vi } from 'vitest'
import { fake } from '@/js/test/fake'
import { loadErrorMessage, loadIntoDialog } from './dialog'

const { http, modal, Modal } = vi.hoisted(() => {
    // What the request answers: a page, or an error it fails with
    const http: { outcome: string | Error } = { outcome: '' }
    // A class, which the dialog checks its instance against
    class Modal {
        setError = vi.fn()
        static getOrCreateInstance = () => modal
    }
    const modal = new Modal()

    return { http, modal, Modal }
})

vi.mock('@silarhi/app-js/http', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@silarhi/app-js/http')>()),
    getHtml: async () => {
        if (http.outcome instanceof Error) {
            throw http.outcome
        }
        return http.outcome
    },
}))

vi.mock('@tabler/core', () => ({ Modal }))

describe('loadIntoDialog', () => {
    it('shows the page, then runs the callback', async () => {
        http.outcome = '<div class="modal-dialog">Me déconnecter</div>'
        const dialog = { innerHTML: '' }
        const onLoaded = vi.fn()

        await loadIntoDialog(fake<HTMLElement>(dialog), '/login', onLoaded)

        expect(dialog.innerHTML).toBe('<div class="modal-dialog">Me déconnecter</div>')
        expect(onLoaded).toHaveBeenCalledOnce()
        expect(modal.setError).not.toHaveBeenCalled()
    })

    it.each([[new HttpError(500, '')], [new TypeError('Failed to fetch')]])(
        'shows an error instead of the spinner when the content cannot be loaded (%s)',
        async (error) => {
            http.outcome = error
            modal.setError.mockClear()
            const dialog = { innerHTML: 'spinner' }
            const onLoaded = vi.fn()

            await loadIntoDialog(fake<HTMLElement>(dialog), '/login', onLoaded)

            expect(onLoaded).not.toHaveBeenCalled()
            expect(dialog.innerHTML).toBe('spinner')
            expect(modal.setError).toHaveBeenCalledWith(loadErrorMessage(error))
        }
    )
})

describe('loadErrorMessage', () => {
    it('says why the request failed', () => {
        expect(loadErrorMessage(new HttpError(404, ''))).toBe(
            "Le contenu n'a pas pu être chargé. Ce que vous demandez n'existe plus."
        )
    })

    it('tells a lost connection apart', () => {
        expect(loadErrorMessage(new TypeError('Failed to fetch'))).toBe(
            "Le contenu n'a pas pu être chargé. La connexion au serveur a échoué : vérifiez votre réseau, puis réessayez."
        )
    })
})
