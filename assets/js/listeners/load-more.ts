import { defineListener } from '@silarhi/app-js'
import { hideSpinner, showSpinner } from '@/js/utils/buttons'
import { failureMessage, getHtml } from '@/js/utils/http'

/**
 * Load the next page of results and insert it before the button, then mount
 * the new content.
 */
export default defineListener<HTMLElement>({
    selector: '.more',
    connect(element, { app }) {
        const onClick = async (e: Event) => {
            e.preventDefault()

            element.setAttribute('disabled', 'disabled')
            showSpinner(element, { spaced: true })

            const wrapper = element.parentElement
            const previousContainer = wrapper?.previousElementSibling
            let html: string
            try {
                // Without an href, the current page is read again, as jQuery did for an empty URL
                html = await getHtml(element.getAttribute('href') ?? '')
            } catch (error) {
                hideSpinner(element)
                element.removeAttribute('disabled')
                app.get('toastManager').createToast('error', failureMessage("La suite n'a pas pu être chargée.", error))
                return
            }
            const currentContainer = document.createElement('div')
            currentContainer.innerHTML = html
            wrapper?.remove()
            previousContainer?.after(currentContainer)
            app.mount(currentContainer)
        }

        element.addEventListener('click', onClick)

        return () => element.removeEventListener('click', onClick)
    },
})
