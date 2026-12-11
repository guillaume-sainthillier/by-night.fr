import { definePage } from '@silarhi/app-js'
import { Tab } from '@tabler/core'

/**
 * A member's or a publisher's page. Its lists of events load their next pages through the load-more listener.
 */
export default definePage(() => {
    // A link to a tab opens it: "Mes sorties" leads to the past ones as #passes
    const { hash } = window.location
    const trigger = hash && document.querySelector<HTMLElement>(`[data-bs-toggle="tab"][href="${CSS.escape(hash)}"]`)
    if (trigger) {
        const tab = Tab.getOrCreateInstance(trigger)
        if (tab instanceof Tab) {
            tab.show()
        }
    }
})
