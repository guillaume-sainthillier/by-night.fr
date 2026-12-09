import { Modal } from '@tabler/core'
import { getFailureMessage, getHtml } from '@/js/utils/http'

/**
 * The message the shared dialog shows when its content cannot be loaded, or its form sent: why the request failed.
 */
export function loadErrorMessage(error: unknown): string {
    return `Le contenu n'a pas pu être chargé. ${getFailureMessage(error)}`
}

/**
 * Loads a page into the shared dialog (#dialog_details, showing its spinner), then runs `onLoaded`. A page that cannot
 * be loaded replaces the spinner with an error.
 */
export async function loadIntoDialog(dialog: HTMLElement, url: string, onLoaded: () => void): Promise<void> {
    let html: string
    try {
        html = await getHtml(url)
    } catch (error) {
        const modal = Modal.getOrCreateInstance(dialog)
        if (modal instanceof Modal) {
            modal.setError(loadErrorMessage(error))
        }

        return
    }

    dialog.innerHTML = html
    onLoaded()
}
