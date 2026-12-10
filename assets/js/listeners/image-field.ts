import { defineListener } from '@silarhi/app-js'
import { formatSize } from '@/js/listeners/dropzone'

/**
 * What the status of an image field says: the picked file's name and weight, else its hint.
 */
export function pickedStatus(file: { name: string; size: number } | undefined, hint: string): string {
    return file ? `${file.name} · ${formatSize(file.size)}` : hint
}

/**
 * An image field (vich_image_widget, form/fields.html.twig): its status names the picked file, "Annuler" puts the
 * current image back, and picking a file keeps the image from being deleted (the picked one replaces it). The dropzone
 * listener previews the file; the CSS swaps the current image for it and the delete toggle for "Annuler".
 */
export default defineListener<HTMLElement>({
    selector: '.image-field',
    connect(field) {
        const input = field.querySelector<HTMLInputElement>('input[type="file"]')
        if (!input) {
            return
        }
        const status = field.querySelector<HTMLElement>('[data-image-field-status]')
        const reset = field.querySelector<HTMLButtonElement>('[data-image-field-reset]')
        const remove = field.querySelector<HTMLInputElement>('[data-image-field-delete]')
        const hint = status?.textContent?.trim() ?? ''

        const onChange = () => {
            const file = input.files?.[0]
            if (status) {
                status.textContent = pickedStatus(file, hint)
            }
            if (file && remove) {
                remove.checked = false
            }
        }

        const onReset = () => {
            input.value = ''
            input.dispatchEvent(new Event('change', { bubbles: true }))
            input.focus()
        }

        input.addEventListener('change', onChange)
        reset?.addEventListener('click', onReset)

        return () => {
            input.removeEventListener('change', onChange)
            reset?.removeEventListener('click', onReset)
        }
    },
})
