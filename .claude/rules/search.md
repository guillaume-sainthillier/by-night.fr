---
paths:
    - 'config/packages/fos_elastica.yaml'
    - 'src/SearchRepository/**'
    - 'tests/SearchRepository/**'
    - 'src/Elasticsearch/**'
    - 'tests/Elasticsearch/**'
    - 'src/Search/**'
    - 'tests/Search/**'
    - 'src/EventListener/PopulateListener.php'
    - 'templates/search/**'
---

# Search

Elasticsearch indexes defined in `config/packages/fos_elastica.yaml`:

- `event` index with French language analyzers
- Async document persistence: FOSElastica's `listener.async` on every index, its messages held until an import batch commits and coalesced per index and action (`TransactionalMessageDispatcher` is the bundle's `messenger.bus`, `DocumentsActionCoalescer`); `EagerLoadingObjectPersister` loads a batch's associations at once, for the worker and the populate alike
- Keywords (`/recherche`, the agenda's `?term=`, the header search): `EventElasticaRepository::createKeywordsQuery()`, every word required but the stop words (`french_stop`, search side only), found as typed across the fields naming the event first, then inflected, in a theme, in the description, and with a typo in the name last (`Fuzzy`: never on the first letter). Ties go by the next date; the header search also matches the beginnings of words (`name.autocomplete`). `/recherche` and the header search take the page's `?city=` slug, whose events and those around score up to ×3. The nightly audiences keep their own query (`createTypeKeywordsQuery()`)
- `place` index: the venues with a page (`Place::isSearchable()`: a city or a country), those without events to come too, for `/recherche` ("Les lieux") and the header search (`PlaceElasticaRepository`: every word but the stop words and single letters, across name, town, postal code and street, apostrophes read as spaces; a venue named exactly as typed first, `name.exact`; then the venues with events to come and those around the page's city). Its analyzers keep the names production's index was created with (`text_analyzer`, `autocomplete_index`, `text_search`): a change of their definition is applied in place (close, `_settings`, open, `_mapping` for a new field, `_update_by_query`), the code of both versions then works against it. Paged by id ranges (`pagination_mode: id_range`). The SQL writes that bypass its listener refresh it themselves (`App\Elasticsearch\PlaceDocuments`): the nightly counts (`UpcomingEventCounter`, the count ranks a venue) and `app:places:remove-eventless`. A first populate needs the index created first (`fos:elastica:reset --index=place`): `PopulateListener` sets the refresh interval of an existing index
- A change of the mapping or the analyzers needs `bin/console fos:elastica:populate --index=event --reverse` (`--reverse`: the newest events first, the pages being blocks of ids) (the index is recreated: about 15 min of partial results, and the queries naming a new analyzer fail until it starts)
