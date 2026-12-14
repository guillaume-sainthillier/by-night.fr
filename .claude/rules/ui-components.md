---
paths:
    - 'templates/**'
    - 'assets/icons/**'
    - 'assets/js/icons/**'
    - 'config/packages/ux_icons.yaml'
    - 'config/packages/silarhi_ux_icons_js.yaml'
---

# UI components and icons

Part of the frontend code style (`frontend.md`).

- Generic Tabler markup comes from `silarhi/tabler-ux-components` (`<twig:Tabler:Empty>`, `Alert`, `Badge`, `Card`, `Modal`…, https://tabler-ux-components.silarhi.dev), composed with their sub-components (`<twig:Tabler:Empty:Title>`); its `icon` props take the UX Icons names (`lucide:bell`). The empty states use it; the rest of the templates still write the Tabler classes by hand: move them over as they are touched. A link that navigates stays `<a class="btn">`: `Tabler:Button` gives every link `role="button"`, right for the links that open a modal (`modal`) but not for the others. A card whose content defines Twig blocks (`layouts/simple.html.twig`) stays hand-written too: blocks inside a component's content are the component's, a child template could no longer override them The app's own components (`templates/components/`) are the domain ones (`Event:Card`, `Publisher:Avatar`…)
- Icons are the SVG files of `assets/icons/`, rendered by `<twig:Tabler:Icon>` (silarhi/tabler-ux-components) in Twig and, in TypeScript, from the dump `silarhi/ux-icons-js-bundle` writes into `assets/js/icons/index.js` with the `ux_icons` attributes, on every cache rebuild or with `bin/console ux-icons-js:dump` (`lucide:trash-2` is `LucideTrash2Icon`): `renderIcon()` of `@silarhi/ux-icons-js` for HTML strings, `UXIcon` of `@silarhi/ux-icons-js/preact` in the Preact components, never drawn by hand. The dump is committed, so the frontend builds without PHP: commit it again after adding an SVG or changing `ux_icons` (prod dumps to `var/icons` instead, see `config/packages/silarhi_ux_icons_js.yaml`). A `class` replaces the configured `icon` class, as in Twig
