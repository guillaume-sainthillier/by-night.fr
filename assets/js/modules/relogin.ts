import { defineModule } from '@silarhi/app-js'
import { path } from '@/js/router'
import { LOGIN_NEEDED_EVENT } from '@/js/utils/http'

/** Marks the page the relogin tab lands on once the member logged in again */
const FROM_RELOGIN = 'fromRelogin'

/** Dispatched by the relogin tab on the document of the page that opened it */
const RELOGGED_EVENT = 'app:relogged'

/**
 * The login page, leading back to this page marked as the relogin tab's (LoginTargetPath): its fragment left out, which
 * the page would act on again ("#participer")
 */
export function getReloginUrl(location: Pick<Location, 'href'>): string {
    const target = new URL(location.href)
    target.searchParams.set(FROM_RELOGIN, '1')

    return path('app_login', { _query: { _target_path: `${target.pathname}${target.search}` } })
}

/**
 * In the relogin tab, once logged in: tells the page that opened it, and closes. Without that page (closed, gone to
 * another site, a link shared), it stays, without the mark
 */
function notifyOpener() {
    const url = new URL(window.location.href)
    url.searchParams.delete(FROM_RELOGIN)
    window.history.replaceState(null, '', url)

    const opener: Window | null = window.opener
    if (!opener || opener.closed) {
        return
    }

    try {
        opener.document.dispatchEvent(new Event(RELOGGED_EVENT))
    } catch {
        // The page that opened it left the site: its document is out of reach
        return
    }
    window.close()
}

/**
 * Offers to log in again in a new tab when a request answers that the member's login is gone (an expired session, a
 * logout in another tab; see App\Security\LoginNeededListener and assets/js/utils/http.ts), so that the page and what
 * was typed in it stay. Once logged in, that tab tells this page and closes: the member can try again. Runs once at
 * App.start().
 */
export default defineModule(function relogin({ app }) {
    if (new URL(window.location.href).searchParams.has(FROM_RELOGIN)) {
        notifyOpener()
    }

    // Concurrent requests each say the login is gone: one prompt
    let prompting = false
    document.addEventListener(LOGIN_NEEDED_EVENT, () => {
        if (prompting) {
            return
        }

        prompting = true
        // Deferred to the next task: SweetAlert2 shows one popup at a time, and the error toast the request's caller
        // shows right away would replace the prompt
        setTimeout(async () => {
            try {
                const confirmed = await app.get('modalManager').createConfirm({
                    icon: 'info',
                    title: 'Vous avez été déconnecté',
                    text: 'Reconnectez-vous dans un nouvel onglet : cette page reste ouverte, rien de ce que vous y avez saisi ne sera perdu.',
                    confirmButtonText: 'Me reconnecter',
                    cancelButtonText: 'Plus tard',
                    focusConfirm: true,
                    focusCancel: false,
                })
                if (confirmed) {
                    window.open(getReloginUrl(window.location), '_blank')?.focus()
                }
            } finally {
                prompting = false
            }
        })
    })

    document.addEventListener(RELOGGED_EVENT, () => {
        app.get('modalManager').hideModals()
        app.get('toastManager').createToast('success', 'Vous êtes de nouveau connecté : vous pouvez réessayer.')
    })
})
