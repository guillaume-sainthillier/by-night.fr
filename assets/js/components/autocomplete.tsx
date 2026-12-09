import { type AutocompleteSource, autocomplete } from '@algolia/autocomplete-js'
import type { UXIconData } from '@silarhi/ux-icons-js'
import { UXIcon } from '@silarhi/ux-icons-js/preact'
import { Fragment, h, render } from 'preact'
import '@algolia/autocomplete-theme-classic'
import { createLocalStorageRecentSearchesPlugin } from '@algolia/autocomplete-plugin-recent-searches'
import { getJson } from '@silarhi/app-js/http'
import { Offcanvas } from '@tabler/core'
import hotkeys from 'hotkeys-js'
import groupBy from 'lodash/groupBy'
import {
    LucideChevronRightIcon,
    LucideCrosshairIcon,
    LucideDramaIcon,
    LucideLandmarkIcon,
    LucideSearchIcon,
    LucideTagsIcon,
    LucideTrash2Icon,
    LucideTriangleAlertIcon,
    LucideUserIcon,
} from '@/js/icons'
import { path } from '@/js/router'
import { splitHighlights } from '@/js/utils/highlight'
import { getFailureMessage, isAbortError } from '@/js/utils/http'
import { createLatestRequest } from '@/js/utils/latestRequest'
import { plural } from '@/js/utils/plural'
import { searchPageHref } from '@/js/utils/searchPage'

type HighlightedAttribute = 'label' | 'shortDescription'

/** The marks of the query in a hit's fields */
type Highlights = Partial<Record<HighlightedAttribute, { value: string }>>

/**
 * A hit of the global search (App\Api\ApiResource\SearchResult), from /api/search or /api/search/suggestions
 */
type SearchResult = {
    id: string
    type: string
    category: string
    label: string
    shortDescription: string
    description?: string | null
    url: string
    highlightResult?: Highlights | null
}

/** API Platform's collection (JSON-LD) */
type SearchCollection = {
    member?: SearchResult[]
}

/**
 * An item the panel lists: a hit, or a recent search as the plugin stores it, which may be the query submitted
 * without a hit ({ id, label })
 */
type Item = { id: string; label: string } & Partial<SearchResult>

/** An item marked by the plugin, against the query typed now */
type DisplayedItem = Item & { _highlightResult?: Highlights }

export interface AutocompleteInitOptions {
    autocompleteSelector?: string
    container?: ParentNode
    searchPlaceholder?: string
    inputPlaceholder?: string
    /** The slug of the page's city, whose events the search puts first */
    city?: string | null
    enableHotkeys?: boolean
}

export interface GlobalAutocomplete {
    show: () => void
    unload: () => void
    teardown: () => void
}

export default function init({
    autocompleteSelector = '#autocomplete',
    container = document,
    searchPlaceholder = 'Recherche globale',
    inputPlaceholder = 'Rechercher des événements, villes, lieux, membres…',
    city = null,
    enableHotkeys = true,
}: AutocompleteInitOptions): GlobalAutocomplete | undefined {
    const autocompleteEl = container.querySelector<HTMLElement>(autocompleteSelector)
    // Hidden (no box, as jQuery's :visible saw it): nothing to search from
    if (!autocompleteEl || 0 === autocompleteEl.getClientRects().length) {
        return
    }

    const recentSearchesPlugin = createLocalStorageRecentSearchesPlugin<Item>({
        key: `${autocompleteSelector}-v2`,

        transformSource({ source, onRemove }) {
            return {
                ...source,
                getItems(params) {
                    const items = source.getItems(params)
                    // The plugin's source answers at once, with a flat list. It also saves the query submitted without
                    // a hit ({ id, label }): nothing to open
                    return Array.isArray(items)
                        ? items.filter((item): item is Item => !Array.isArray(item) && Boolean(item.url))
                        : items
                },
                getItemUrl({ item }) {
                    return item.url
                },
                onSelect({ event, state }) {
                    if (state.status === 'loading') {
                        event.preventDefault()
                    }
                },
                templates: {
                    ...source.templates,
                    header() {
                        return (
                            <Fragment>
                                <span className="aa-SourceHeaderTitle">Recherches récentes</span>
                                <div className="aa-SourceHeaderLine" />
                            </Fragment>
                        )
                    },
                    item({ item }) {
                        return <ResultItem item={item} onRemove={onRemove} />
                    },
                },
            }
        },
    })

    const addRecentSearchItem = (item: Item) => recentSearchesPlugin.data?.addItem(item)

    /**
     * One source per type of hit, in the order of the API. Among the suggestions of the empty panel, the categories
     * and the cities are chips: shortcuts, not searches to come back to.
     */
    const toSources = (results: SearchResult[], suggestions = false): AutocompleteSource<Item>[] => {
        const sources: AutocompleteSource<Item>[] = []
        for (const [type, items] of Object.entries(groupBy(results, 'type'))) {
            const asChips = suggestions && CHIP_TYPES.includes(type)
            sources.push({
                sourceId: asChips ? `chips-${type}` : type,
                getItemUrl({ item }) {
                    return item.url
                },
                getItems() {
                    return items
                },
                onSelect({ item }) {
                    if (!asChips) {
                        // Without the marks of today's query, which would stay on it
                        addRecentSearchItem({ ...item, highlightResult: undefined })
                    }
                },
                templates: {
                    header() {
                        return (
                            <Fragment>
                                <span className="aa-SourceHeaderTitle">{items[0].category}</span>
                                <div className="aa-SourceHeaderLine" />
                            </Fragment>
                        )
                    },
                    item({ item }) {
                        return asChips ? <Chip item={item} /> : <ResultItem item={item} />
                    },
                },
            })
        }

        return sources
    }

    // Fetched on the first opening only, and again after a failure
    let suggestions: Promise<SearchResult[]> | null = null
    const loadSuggestions = (): Promise<SearchResult[]> => {
        suggestions ??= getJson<SearchCollection>(path('api_search_suggestions', { _query: { city } }), {
            headers: { Accept: 'application/ld+json' },
        })
            .then((response) => response.member || [])
            .catch((error) => {
                console.error('Search suggestions error:', error)
                suggestions = null

                return []
            })

        return suggestions
    }

    const searches = createLatestRequest<SearchCollection>()
    const { destroy } = autocomplete<Item>({
        container: autocompleteEl,
        placeholder: inputPlaceholder,
        openOnFocus: true,
        defaultActiveItemId: 0,
        detachedMediaQuery: '',
        translations: {
            detachedCancelButtonText: 'Annuler',
            detachedSearchButtonTitle: 'Rechercher',
            clearButtonTitle: 'Effacer',
            submitButtonTitle: 'Rechercher',
        },
        plugins: [recentSearchesPlugin],
        // Build the panel with the app's Preact: autocomplete-js otherwise creates its vnodes with its own Preact,
        // and `render` below would mount another Preact's vnodes.
        renderer: { createElement: h, Fragment, render },
        render({ children, state, refresh }, root) {
            const searchError = getSearchError(state)
            render(
                <Fragment>
                    {searchError && <SearchError message={searchError} onRetry={refresh} inline />}
                    {children}
                    {state.query && state.status === 'idle' && state.collections.length > 0 && (
                        <div className="aa-PanelFooter">
                            <a href={searchPageHref(city, state.query)} className="aa-ViewAllLink">
                                Voir tous les résultats pour «&nbsp;<strong>{state.query}</strong>&nbsp;»
                            </a>
                        </div>
                    )}
                </Fragment>,
                root
            )
        },
        renderNoResults({ state, refresh }, root) {
            if (state.status === 'loading') {
                return render(
                    <div className="aa-PanelLayout">
                        <div className="d-flex flex-column justify-content-center align-items-center text-center p-4">
                            <div className="spinner-border text-primary" role="status">
                                <span className="visually-hidden">Chargement…</span>
                            </div>
                            <h2 className="mt-4 h5">Recherche en cours…</h2>
                        </div>
                    </div>,
                    root
                )
            }

            // Detached, the panel stays open without a hit: this must render, or it keeps showing what it showed
            // before (the last recent search just removed)
            if (!state.query) {
                return render(
                    <div className="aa-PanelLayout">
                        <div className="d-flex flex-column justify-content-center align-items-center text-center p-4">
                            <UXIcon icon={LucideSearchIcon} width="40" height="40" className="text-muted" />
                            <p className="mt-3 mb-0 text-muted">
                                Le nom d'un événement, d'une ville, d'un lieu ou d'un membre&nbsp;: quelques lettres
                                suffisent.
                            </p>
                        </div>
                    </div>,
                    root
                )
            }

            if (state.status !== 'idle') {
                return
            }

            const searchError = getSearchError(state)
            if (searchError) {
                return render(<SearchError message={searchError} onRetry={refresh} />, root)
            }

            return render(
                <div className="aa-PanelLayout">
                    <div className="d-flex flex-column justify-content-center align-items-center text-center p-4">
                        <UXIcon icon={LucideSearchIcon} width="40" height="40" className="text-muted" />
                        <h2 className="mt-4 display-4">
                            Aucun résultat pour <strong>«&nbsp;{state.query}&nbsp;»</strong>.
                        </h2>
                        <a href={searchPageHref(city, state.query)} className="btn btn-primary mt-3">
                            Essayer la recherche avancée
                        </a>
                    </div>
                </div>,
                root
            )
        },
        getSources({ query, setContext }) {
            if (!query) {
                // The query cleared: the search still on its way is of no use
                searches.abort()
                setContext({ searchError: null })

                return loadSuggestions().then((results) => toSources(results, true))
            }

            // A failure shows in the panel (SearchError), with no results. An aborted request (the search closed, the
            // query cleared) is no failure
            return searches
                .run((signal) =>
                    getJson<SearchCollection>(path('api_search', { _query: { city } }), {
                        params: { q: query },
                        headers: { Accept: 'application/ld+json' },
                        signal,
                    })
                )
                .then(
                    (response) => {
                        setContext({ searchError: null })
                        // Extract results from API Platform's 'member' array
                        return toSources(response.member || [])
                    },
                    (error: unknown) => {
                        setContext({ searchError: isAbortError(error) ? null : getFailureMessage(error) })

                        return []
                    }
                )
        },
    })

    const isMacOS = /(Mac|iPhone|iPod|iPad)/i.test(navigator.platform) || navigator.appVersion.indexOf('Mac') !== -1
    // The button that opens the detached search
    const autocompleteBtn = autocompleteEl.querySelector<HTMLButtonElement>('.aa-Autocomplete button')

    const placeholder = autocompleteBtn?.querySelector('.aa-DetachedSearchButtonPlaceholder')
    if (placeholder) {
        placeholder.textContent = searchPlaceholder
    }

    // Close any open offcanvas before the detached overlay opens,
    // otherwise the offcanvas focus trap steals focus from the search input
    autocompleteBtn?.addEventListener('click', () => {
        const offcanvasEl = autocompleteEl.closest<HTMLElement>('.offcanvas-lg, .offcanvas')
        if (offcanvasEl) {
            const instance = Offcanvas.getInstance(offcanvasEl)
            if (instance instanceof Offcanvas) {
                instance.hide()
            }
        }
    })

    if (enableHotkeys) {
        const kbd = document.createElement('kbd')
        kbd.textContent = isMacOS ? 'Cmd + K' : 'Ctrl + K'
        autocompleteBtn?.append(kbd)

        hotkeys('ctrl+k,cmd+k', (event) => {
            event.preventDefault()
            autocompleteBtn?.click()
        })
    }

    return {
        show() {
            autocompleteBtn?.click()
        },
        unload() {
            if (enableHotkeys) {
                hotkeys.unbind('ctrl+k,cmd+k')
            }
        },
        teardown() {
            searches.abort()
            destroy()
        },
    }
}

/** Why the search request failed, as getSources() keeps it in the context: none when it did not */
function getSearchError({ context }: { context: Record<string, unknown> }): string | null {
    return typeof context.searchError === 'string' ? context.searchError : null
}

/**
 * The search request failed: in place of the results when nothing else is listed, as a line above the other
 * suggestions (the recent searches) with `inline`. "Réessayer" runs the search again.
 */
function SearchError({ message, onRetry, inline = false }: { message: string; onRetry: () => void; inline?: boolean }) {
    if (inline) {
        return (
            <div className="alert alert-danger d-flex align-items-center gap-2 m-2 py-2" role="alert">
                <UXIcon icon={LucideTriangleAlertIcon} className="icon flex-shrink-0" />
                <span className="flex-grow-1">{message}</span>
                <button type="button" className="btn btn-sm btn-outline-danger" onClick={onRetry}>
                    Réessayer
                </button>
            </div>
        )
    }

    return (
        <div className="aa-PanelLayout">
            <div className="d-flex flex-column justify-content-center align-items-center text-center p-4" role="alert">
                <UXIcon icon={LucideTriangleAlertIcon} className="icon-3x text-danger" />
                <h2 className="mt-4 h5 text-danger">La recherche n'a pas pu aboutir</h2>
                <p className="text-muted">{message}</p>
                <button type="button" className="btn btn-outline-danger" onClick={onRetry}>
                    Réessayer
                </button>
            </div>
        </div>
    )
}

const CHIP_TYPES = ['tags', 'cities']

const TYPE_ICONS: Partial<Record<string, UXIconData>> = {
    events: LucideDramaIcon,
    cities: LucideCrosshairIcon,
    places: LucideLandmarkIcon,
    users: LucideUserIcon,
    tags: LucideTagsIcon,
}

function TypeIcon({ type, className = '' }: { type?: string; className?: string }) {
    return <UXIcon icon={(type && TYPE_ICONS[type]) || LucideSearchIcon} className={`icon ${className}`.trim()} />
}

function HighlightedText({ item, attribute }: { item: DisplayedItem; attribute: HighlightedAttribute }) {
    // A recent search is marked by the plugin, against the query typed now
    const highlightedValue =
        item._highlightResult?.[attribute]?.value || item.highlightResult?.[attribute]?.value || item[attribute] || ''

    // Text nodes only: the value is a member's or a feed's name, not HTML
    return (
        <span>
            {splitHighlights(highlightedValue).map(({ text, highlighted }, index) =>
                highlighted ? (
                    <mark key={index} className="aa-HighlightedText p-0">
                        {text}
                    </mark>
                ) : (
                    <Fragment key={index}>{text}</Fragment>
                )
            )}
        </span>
    )
}

function Chip({ item }: { item: Item }) {
    return (
        <a href={item.url} className="aa-ItemLink aa-Chip">
            {item.label}
            {item.shortDescription && (
                <span
                    className="aa-ChipCount"
                    title={plural(Number(item.shortDescription), {
                        one: '# sortie à venir',
                        other: '# sorties à venir',
                    })}
                >
                    {item.shortDescription}
                </span>
            )}
        </a>
    )
}

function ResultItem({ item, onRemove }: { item: DisplayedItem; onRemove?: (id: string) => void }) {
    return (
        <a href={item.url} className="aa-ItemLink">
            <div className="aa-ItemContent">
                <div className="aa-ItemIcon">
                    <TypeIcon type={item.type} />
                </div>
                <div className="aa-ItemContentBody">
                    <div className="aa-ItemContentTitle">
                        <HighlightedText item={item} attribute="label" />
                        {item.shortDescription && (
                            <small className="text-muted ms-2">
                                <HighlightedText item={item} attribute="shortDescription" />
                            </small>
                        )}
                    </div>
                    {item.description && <div className="aa-ItemContentDescription">{item.description}</div>}
                </div>
            </div>
            <div className="aa-ItemActions">
                {onRemove && (
                    <button
                        type="button"
                        className="aa-ItemActionButton aa-DesktopOnly"
                        title="Supprimer cette recherche"
                        aria-label="Supprimer cette recherche"
                        onClick={(event) => {
                            event.preventDefault()
                            event.stopPropagation()
                            onRemove(item.id)
                        }}
                    >
                        <UXIcon icon={LucideTrash2Icon} width="20" height="20" />
                    </button>
                )}
                <button
                    className="aa-ItemActionButton aa-DesktopOnly aa-ActiveOnly"
                    type="button"
                    title="Sélectionner"
                    aria-label="Sélectionner"
                >
                    <UXIcon icon={LucideChevronRightIcon} width="20" height="20" />
                </button>
            </div>
        </a>
    )
}
