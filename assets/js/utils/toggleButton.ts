import type ToastManager from '@/js/services/modals/ToastManager'
import { failureMessage } from '@/js/utils/http'

export interface ToggleButtonOptions<T> {
    toastManager: Pick<ToastManager, 'createToast'>
    /** The class the button has while the state is on */
    activeClass: string
    /** Disables the button while its request runs, or gives it back */
    disable: (disabled: boolean) => void
    /** Sends the state asked: undefined when the API answers no JSON (a redirect to a page) */
    save: (on: boolean) => Promise<T | undefined>
    /** What could not be saved, ahead of why */
    failure: string
    /** Shows the state saved */
    saved: (state: T) => void
}

/**
 * A button turning a state of the member on or off through the API ("J'y vais", "Suivre"): disabled while its request
 * runs, given back with a toast when it fails. A button with a `data-intent` ("participer", "suivre") also records the
 * click a visitor made before logging in: the login leads back to the page with that fragment (LoginTargetPath), and
 * the button is clicked once for them, unless its state is already on. Returns the cleanup.
 */
export function connectToggleButton<T>(element: HTMLElement, options: ToggleButtonOptions<T>): () => void {
    const toggle = async () => {
        options.disable(true)
        let state: T | undefined
        try {
            state = await options.save(!element.classList.contains(options.activeClass))
        } catch (error) {
            options.disable(false)
            options.toastManager.createToast('error', failureMessage(options.failure, error))
            return
        }
        // No answer of the API (a redirect to a page): the button stays disabled. A lapsed session fails above
        if (state === undefined) {
            return
        }

        options.disable(false)
        options.saved(state)
    }

    element.addEventListener('click', toggle)

    const { intent } = element.dataset
    if (intent && window.location.hash === `#${intent}`) {
        // Once: a reload or a shared URL must not click again
        window.history.replaceState(null, '', window.location.pathname + window.location.search)
        if (!element.classList.contains(options.activeClass)) {
            toggle()
        }
    }

    return () => element.removeEventListener('click', toggle)
}
