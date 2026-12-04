import { defineListener, on } from '@silarhi/app-js'

/**
 * A button that prints the page (`[data-print]`): the print stylesheet keeps only its `.print-area` when it has one
 * (the recovery codes, components/_print.scss)
 */
export default defineListener<HTMLElement>({
    selector: '[data-print]',
    connect(button) {
        return on(button, 'click', (event) => {
            event.preventDefault()
            window.print()
        })
    },
})
