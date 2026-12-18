---
paths:
    - 'assets/**'
    - 'vite.config.ts'
    - 'vitest.config.ts'
    - 'tsconfig.json'
    - 'biome.json'
    - 'package.json'
    - 'scripts/api-client.mjs'
    - 'templates/base.html.twig'
    - 'config/packages/silarhi_app_js.yaml'
    - 'config/packages/ux_router.yaml'
---

# Frontend Architecture

## JavaScript Application Structure

The frontend uses a modular listener-based architecture with dependency injection, on top of `@silarhi/app-js` (`App`, its service container, and the `defineListener()`, `defineModule()`, `definePage()` helpers; also its DOM helpers `findOne`, `findAll`, `on`, `trigger`, `appendHTML`).

**Main App** (`assets/js/app.ts`, exposed as `window.App`):

- Boots from `window.appParameters`, which `templates/base.html.twig` sets in a classic script before the entry: initializes Sentry, runs every module once (`app.start()`), then mounts the whole document. Without them (the error pages) the app does not start
- Errors caught in a module, a listener or a page go to its `onError` handler (`reportError`)
- `mount(container)` connects every listener to its matching elements inside `container`; call it after inserting HTML by AJAX. Bookkeeping is per element, so an element already connected is skipped
- `unmount(container)` runs the cleanups of every connected element the container covers (and of those already removed from the DOM)
- Stimulus controllers (`assets/controllers/`) are loaded too, through `assets/stimulus_bootstrap.ts`

**Building Blocks**:

1. **Modules** (`assets/js/modules/`): Functions run once at `start()`, declared with `defineModule(function name() {…})` (a named function: its name tags the errors sent to Sentry), bound to `document`/`window`, never to elements inside `body`
    - `autocomplete.ts` - Algolia autocomplete search
    - `relogin.ts` - Offers to log in again in a new tab when a request says the login is gone
    - `scroll-to-top.ts` - Scroll behavior
    - `view-transitions.ts` - Names the card picture the cross-document view transition morphs into the event's poster

2. **Listeners** (`assets/js/listeners/`): `{selector, connect}` objects declared with `defineListener<E>({…})` and registered in `app.ts`, `E` being the element its selector matches; `connect(element, {app})` runs once per matching element and may return a cleanup. The selector is only evaluated when a container mounts, so it must not match on state JS toggles later
    - `form-confirm.ts` - Confirmation before a form is sent
    - `form-errors.ts` - Client-side form validation
    - `like.ts` - Event favoriting
    - `popup.ts` - Modal interactions
    - etc.

3. **UI Services** (`assets/js/services/ui/`): Heavy third-party widgets wrapped as services exporting a `create()` function, imported only by the page entry points that need them (statically, or via dynamic `import()` as in `assets/js/listeners/image-previews.ts`)
    - `DatepickerService.ts` - Date and date range picker (vanilla-calendar-pro)
    - `SliderService.ts` - Range sliders (nouislider)
    - `TagsService.ts` - Tag inputs (tom-select)
    - `WysiwygService.ts` - Rich text editor (Jodit)
    - `AutocompleteService.ts` - Autocomplete inputs (@tarekraafat/autocomplete.js)
    - `LightboxService.ts` - Image lightbox (GLightbox)
    - `MapService.ts` - Venue map (MapLibre GL, OpenFreeMap styles)
    - `TimepickerService.ts` - Time picker (vanilla-calendar-pro, Maskito input mask)
    - `tomSelectFr.ts` - French strings shared by the tom-select instances (not a service)

**Page-Specific Scripts** (`assets/js/pages/`):

- Separate entry points for each major page (agenda, event_details, profile, etc.), included only on their routes to reduce bundle size
- Each default-exports its initializer (`export default definePage(…)`), imported by the `pages` loaders of `app.ts`: the entry tag of its template only preloads that chunk (same file, loaded once). A second page of the same file is a named export its loader picks (`agenda_map`)
- A template runs it with the `load_page()` Twig function (`silarhi/app-js-bundle`): `<div {{ load_page('agenda', {…}) }}>` emits a `data-page` marker, and the app's built-in `data-page` listener calls the initializer (after every other listener) with `{app, container, ...params}` once its chunk has loaded; the initializer may return a cleanup

**Dependency Injection** (the `@silarhi/app-js` container):

- Lazy: each service is built by its factory on first `get()`, then shared
- Services registered in `assets/js/services.ts` (`defineServices()`), typed by declaration merging into the package's `ServiceMap` (and the parameters into `ParameterMap`)
- Access via `app.get('serviceName')` or `window.App.get('serviceName')`, which returns the registered type; parameters via `app.getParameter('locale')`

**Key Services**:

- `modalManager` - Bootstrap modal wrapper
- `toastManager` - Toast notifications
- `collectionManager` - Symfony form collections: `@silarhi/app-js/form`'s `CollectionManager` (a service like the others; `collectionListener('collectionManager')` in `app.ts` hands it the add/remove buttons; `collection.add`/`added`/`remove`/`removed` events, bubbling, typed by the package)

**Vite Configuration** (`vite.config.ts`):

- `@symfony/reprise` plugin: writes `public/build/entrypoints.json` + `manifest.json`, read by the `reprise_entry_link_tags()` / `reprise_entry_script_tags()` Twig functions; registers the Stimulus controllers (`assets/controllers.json`) and copies `assets/images` to `public/build/images`
- One entry point per page (`app`, `admin`, and each `assets/js/pages/*.ts` listed in `pages`)
- JSX compiled for Preact with the automatic runtime (`importSource: 'preact'`), no `h` import needed
- `@` aliases `assets/`
- `pnpm dev` / `pnpm watch` build with sourcemaps and without minification; no PurgeCSS
- Sass uses the module system: every stylesheet starts with `@use '<path>/core' as *;` (`assets/scss/_core.scss` configures Tabler once with `@forward … with (…)` and forwards the site's tokens from `_variables.scss`); `ui/_tabler.scss` is the curated list of Tabler partials. Custom properties are written bare (`var(--primary)`, as in Tabler's sources): a PostCSS step in `vite.config.ts` prefixes those of `assets/scss` with `--bs-`
- `build.cssTarget` is Tabler's browser baseline (Chrome 123, Firefox 128, Safari 17.5): below it Lightning CSS would polyfill `light-dark()` and break the `data-bs-theme="dark"` islands

**Code Style**:

- TypeScript (`tsconfig.json`): `strict`, no `any`, no `@ts-ignore`; untyped third-party code gets a narrow shim in `assets/types/` (`declare module`). No jQuery: AJAX goes through `@silarhi/app-js/http`'s helpers (`getHtml`, `sendJson`, `postForm`, `request`), imported from `assets/js/utils/http.ts`, which sends `X-Requested-With` as the server expects and fails on an answer outside 2xx with an `HttpError` (`statusOf()`, `errorBody()`); `postForm()` sends the form as multipart, files included. The API Platform operations are called through the functions of `assets/js/api/generated.ts` instead, one per operation named after its `name` (`api_event_participation` is `apiEventParticipation(id, { going })`, `apiSearch({ q, city })`), their parameters, bodies and answers typed (`Search`, `City`…, never a type written by hand for an answer). They send through `assets/js/api/fetcher.ts`: `request()` of `assets/js/utils/http.ts` (same `X-Requested-With`, `HttpError` and lost-login prompt), in plain JSON (a collection is a list), resolving to the body, `undefined` when the answer is not JSON (a page a redirect leads to). An optional query parameter is passed as `undefined`, never `null` (sent as "null"). orval generates that file from API Platform's OpenAPI description with `pnpm api:client` (`scripts/api-client.mjs`, which keeps only the JSON format and marks required the properties of the answers that cannot be null: API Platform lists only those with a constraint): run it after changing an API resource and commit it (CI runs `pnpm api:client --check`). Tests mock `@/js/api/generated`. The autocompletes and tags fields take a `search(query)` (`(q) => apiCities({ q })`), not a URL. A caller keeps its own error UI and says what failed, `getFailureMessage(error)` says why (no connection, the site down behind its proxy, the error status), `failureMessage(what, error)` both in one sentence for a toast; an aborted request (`isAbortError()`) is no failure. A search sent as the user types goes through `createLatestRequest()` (`assets/js/utils/latestRequest.ts`): a new request aborts the previous one, which settles with the newest answer. Tests pass their plain-object doubles through `fake<T>()` (`assets/js/test/fake.ts`) and connect a listener with `connectListener()` of `@silarhi/app-js/testing` (`connectListenerWithoutCleanup()` where it leaves nothing to clean up), never with its own `connect()`. The generic listeners come from `@silarhi/app-js/listeners`, registered in `app.ts` with their options (OTP autosubmit, password toggle, passkeys); `setHiddenClass('d-none')` there makes app-js hide with Bootstrap's class
- URLs come from the router (`symfony/ux-router`): `path()` of `assets/js/router.ts`, as in Twig, typed with the route names and parameters, never a URL handed over in a `data-*` attribute nor a placeholder replaced (`__QUERY__`). Query parameters go in `_query` (`path('app_search_index', { _query: { q } })`). A route is exposed by its `expose` option (`options: ['expose' => true]`); an API Platform operation is not, the API client names it by its path. The dump (`assets/js/routes/`) is committed like the icons' and written on every cache rebuild, or with `bin/console ux:router:warm-cache` (CI fails when it is stale); prod dumps to `var/routes` instead. A link or a form that works without JS keeps its `href` / `action`, and a URL the server chooses (the next page of a list, a variant of a template) stays in the markup
- The PHP values the scripts share come from `silarhi/app-js-bundle`'s dumps, never copied by hand: an enum marked `#[EnumToJs]` is `assets/js/enums/<Enum>.ts` (`EventBulkAction.Delete`), the public constants of a class marked `#[ConstantsToJs]` are `assets/js/constants/<Class>.ts` (`SearchEvent::MAX_RANGE`, the messages' minimum length). Committed like the routes: run `bin/console app-js:dump` (enums, constants, form shapes) after changing one (CI runs it with `--check --strict`); a class `config/services.yaml` excludes is listed in `constants.paths` of `config/packages/silarhi_app_js.yaml`
- Tabler components and icons: see `ui-components.md`
- Biome (`biome.json`) lints and formats TypeScript and SCSS: 120 char width, single quotes, 4 space indent, no semicolons. `noImportantStyles` and `noDescendingSpecificity` are off (the `!important` are deliberate Bootstrap/Tabler overrides), `noUnknownFunction` is off for SCSS (Sass functions)
- Prettier only for Markdown and YAML
