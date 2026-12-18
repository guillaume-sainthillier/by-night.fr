/**
 * Shows a spinner at the start of a button while its action runs, followed by a space when its text needs one apart.
 */
export const showSpinner = (button: Element, { spaced = false }: { spaced?: boolean } = {}) => {
    const spinner = document.createElement('span')
    spinner.className = 'spinner-border spinner-border-sm'
    spinner.setAttribute('role', 'status')
    spinner.setAttribute('aria-hidden', 'true')
    button.prepend(spinner)
    if (spaced) {
        spinner.after(' ')
    }
}

/**
 * Undoes `showSpinner()`, the space after the spinner included.
 */
export const hideSpinner = (button: Element) => {
    const spinner = button.querySelector(':scope > .spinner-border')
    if (spinner?.nextSibling?.nodeType === Node.TEXT_NODE && spinner.nextSibling.textContent === ' ') {
        spinner.nextSibling.remove()
    }
    spinner?.remove()
}

/**
 * Disables the submit buttons of `container` and shows a spinner in them while a form is sent.
 */
export const loadingButtons = (container: ParentNode) => {
    for (const button of container.querySelectorAll<HTMLButtonElement>('.btn-submit')) {
        button.disabled = true
        showSpinner(button)
    }
}

/**
 * Undoes `loadingButtons()`.
 */
export const resetButtons = (container: ParentNode) => {
    for (const button of container.querySelectorAll<HTMLButtonElement>('.btn-submit')) {
        button.disabled = false
        hideSpinner(button)
    }
}
