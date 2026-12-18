import { defineListener } from '@silarhi/app-js'
import { apiPlaceFollow, apiPublisherFollow } from '@/js/api/generated'
import { plural } from '@/js/utils/plural'
import { connectToggleButton } from '@/js/utils/toggleButton'

const ACTIVE_CLASS = 'btn-primary'

/**
 * The "Suivre" button of a publisher or a venue (<twig:FollowButton>): follows it or stops following it, and says how
 * many follow it. A visitor who clicked it before logging in comes back with the "#suivre" fragment, see
 * connectToggleButton().
 */
export default defineListener<HTMLButtonElement>({
    selector: '.btn-follow',
    connect(button, { app }) {
        const { follow: kind, followId: id = '' } = button.dataset
        const setFollowing = kind === 'place' ? apiPlaceFollow : apiPublisherFollow

        return connectToggleButton(button, {
            toastManager: app.get('toastManager'),
            activeClass: ACTIVE_CLASS,
            disable: (disabled) => {
                button.disabled = disabled
            },
            save: (following) => setFollowing(id, { following }),
            failure: "L'abonnement n'a pas pu être enregistré.",
            saved: (state) => {
                button.classList.toggle(ACTIVE_CLASS, state.following)
                button.setAttribute('aria-pressed', String(state.following))
                const label = button.querySelector('.btn-follow-label')
                if (label) {
                    label.textContent = state.following ? 'Suivi' : 'Suivre'
                }
                const followers = button.parentElement?.querySelector('[data-followers]')
                if (followers) {
                    followers.textContent =
                        state.followers === 0 ? '' : plural(state.followers, { one: '# abonné', other: '# abonnés' })
                }
                if (state.following) {
                    app.get('toastManager').createToast('success', 'Vous serez prévenu de ses nouveaux événements')
                }
            },
        })
    },
})
