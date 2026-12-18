import { defineListener } from '@silarhi/app-js'
import { apiEventParticipation } from '@/js/api/generated'
import { connectToggleButton } from '@/js/utils/toggleButton'

const options = {
    css_selector_like: '.btn-like-event',
    css_active_class: 'btn-primary',
}

/**
 * Says the member goes to an event, or no longer does, when its "J'y vais" button is clicked (PUT /api/events/{id}/participation).
 * A visitor who clicked it before logging in comes back with its `data-intent` ("participer"), see connectToggleButton().
 */
export default defineListener<HTMLElement>({
    selector: options.css_selector_like,
    connect(element, { app }) {
        const { eventId = '' } = element.dataset

        return connectToggleButton(element, {
            toastManager: app.get('toastManager'),
            activeClass: options.css_active_class,
            // A button, or a link styled as one: the attribute disables both
            disable: (disabled) =>
                disabled ? element.setAttribute('disabled', 'disabled') : element.removeAttribute('disabled'),
            save: (going) => apiEventParticipation(eventId, { going }),
            failure: "Votre sortie n'a pas pu être enregistrée.",
            saved: ({ going }) => {
                element.classList.toggle(options.css_active_class, going)
                // The page's other buttons of the same event (the action bar of a phone) follow
                for (const other of document.querySelectorAll<HTMLElement>(options.css_selector_like)) {
                    if (other.dataset.eventId === eventId) {
                        other.classList.toggle(options.css_active_class, going)
                    }
                }
                if (going) {
                    app.get('toastManager').createToast('success', 'Ajouté à vos sorties')
                }
            },
        })
    },
})
