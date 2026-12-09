import { type App, definePage } from '@silarhi/app-js'
import { apiEventUpdate, type EventEventStateInputJsonMergePatch } from '@/js/api/generated'
import { getFailureMessage } from '@/js/utils/http'

/**
 * Switches of the list of events: each patches the event when it changes (PATCH /api/events/{id}), and is disabled
 * until the answer came back. A change the server did not take is undone.
 */
function bindSwitches(
    app: App,
    selector: string,
    body: (checkbox: HTMLInputElement) => EventEventStateInputJsonMergePatch
) {
    for (const checkbox of document.querySelectorAll<HTMLInputElement>(selector)) {
        checkbox.addEventListener('change', async () => {
            checkbox.disabled = true
            try {
                await apiEventUpdate(checkbox.dataset.eventId ?? '', body(checkbox))
            } catch (error) {
                checkbox.checked = !checkbox.checked
                app.get('toastManager').createToast(
                    'error',
                    `La modification n'a pas pu être enregistrée. ${getFailureMessage(error)}`
                )
            } finally {
                checkbox.disabled = false
            }
        })
    }
}

export default definePage(({ app }) => {
    bindSwitches(app, '.draft', (checkbox) => ({ draft: !checkbox.checked }))
    bindSwitches(app, '.cancel', (checkbox) => ({ cancelled: checkbox.checked }))
})
