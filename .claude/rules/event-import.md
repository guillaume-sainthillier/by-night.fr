---
paths:
    - 'src/Parser/**'
    - 'tests/Parser/**'
    - 'src/Import/**'
    - 'tests/Import/**'
    - 'src/Importer/**'
    - 'tests/Importer/**'
    - 'src/Handler/**'
    - 'tests/Handler/**'
    - 'src/Dto/**'
    - 'tests/Dto/**'
    - 'src/EntityFactory/**'
    - 'tests/EntityFactory/**'
    - 'src/EntityProvider/**'
    - 'tests/EntityProvider/**'
    - 'src/Comparator/**'
    - 'tests/Comparator/**'
    - 'src/Ticketing/**'
    - 'tests/Ticketing/**'
    - 'src/MessageHandler/EventBatchHandler.php'
    - 'src/MessageHandler/RemoveSourceEventsHandler.php'
    - 'src/Command/EventsImportCommand.php'
    - 'src/Command/EventsLinkCrossSourceCommand.php'
    - 'src/Utils/SpamDetector.php'
    - 'config/packages/messenger.yaml'
---

# Event Import Pipeline

The system imports events through a multi-stage pipeline:

1. **Parsers** (`src/Parser/`): Fetch and normalize events from external APIs
    - Extend `AbstractParser`, implement `ParserInterface`
    - Each parser has a command name (e.g., `openagenda`, `toulouse.opendata`)
    - Parsers create `EventDto` objects and dispatch them on the Messenger bus (`AbstractParser`), routed to the `parser` transport
    - `parse(?DateTimeImmutable $since)`: `app:events:import` passes the start of the parser's previous successful run (stored in `parser_state`, see `ParserStateRepository`) so incremental sources fetch only what changed since then; `null` (first run, or `--full`) means a full import. `parse($since, $includePast)`: `--whole` (implies `--full`) also asks for the events already over, to backfill; only DataTourisme and OpenAgenda filter them out by default (SowProg always sends them, the affiliate and Toulouse feeds have no history)
    - Sessions: the `Cleaner` drops those starting past `App\Import\SessionHorizon` (the 31st of December three years after this year, or after the year of the first session when it starts later; once a year, not daily, since events are fingerprinted once cleaned): producers repeat a schedule until 2100. An event's search document holds at most `Event::INDEXED_SESSIONS` (1000) sessions, the first to come (`getIndexedSessions()`): Elasticsearch refuses more than 10,000 nested objects per document
    - Removals: a source that says which of its records are gone (OpenAgenda `removed=1`, per agenda; DATAtourisme `isObsolete`) has its parser yield a `RemovedEventDto`; `AbstractParser` dispatches them as `RemoveSourceEvents` (`parser` transport), and `RemoveSourceEventsHandler` hands them to `App\Import\SourceEventRemover`, which flags the events `EventStatus::Removed` + `draft`: out of the listings, search and counts, while `EventVoter` keeps the page open. Listed again, the event comes back (`EventEntityFactory`). SowProg and the affiliate feeds send no tombstone (SowProg lists published events only), so their removals go unnoticed
    - `DataTourismeParser` reads the DATAtourisme API (`DATATOURISME_API_KEY`) through the `datatourisme.client` scoped HTTP client, throttled to the API quotas by the `datatourisme_api` rate limiter (`config/packages/rate_limiter.yaml`)
    - `CDiscountAwinParser` resells Ticketmaster France: its `merchant_product_id` is the Ticketmaster show id (`idmanif`). Each run reads Ticketmaster's France catalogue (`App\Parser\Ticketmaster\TicketmasterCatalogue`, Discovery Feed CSV, `TICKETMASTER_API_KEY` = the app's consumer key) and completes the shows it knows with all their dates, a 2048px picture and the venue's coordinates; without the key or the feed, CDiscount is imported as is. Ticketmaster is no source of its own (no affiliate link): never import it as a parser, its shows would duplicate CDiscount's
    - `FeverImpactParser` (`impact.fever`) reads Fever's plans on Impact, country by country (FR, BE, CH, MC), from the Partner API's catalogue items (`impact.client`, `IMPACT_ACCOUNT_SID` + `IMPACT_AUTH_TOKEN`; the catalogue files are served over FTP only): one item per plan with all its sessions, its Fever columns in Impact's product fields (`columns()`). Gift cards, vouchers at a "Localisation secrète" and the plans without commission (tiers 4 and 5) are left out. Its "City" column is Fever's market, not the town: the town is read from "Location", the market standing in when the address names none (a landmark, a street alone)

2. **Message Queue**: Events are queued in RabbitMQ (Messenger `parser` transport) for async processing

3. **Consumers** (`src/MessageHandler/EventBatchHandler.php`): Process batches of events
    - `DoctrineEventHandler` orchestrates entity resolution and persistence

4. **Entity Resolution** (`src/Handler/`):
    - `EntityProviderHandler`: Resolves DTOs to existing entities (Country, City, Place)
    - `EntityFactoryHandler`: Creates new entities when not found
    - `ComparatorHandler`: Matches DTOs to entities using configurable comparators
    - Cities (`CityComparator`): a city bearing the name (namesakes told apart by the postal code, then the commune's INSEE code, then the population), else the single city of the postal code, else an alias (`CityAlias`: the commune names GeoNames lacks, communes nouvelles "Piré-Chancé", arrondissements "PARIS 9EME", communes déléguées, looked up by `CityComparator::nameKey()`, hyphens read as spaces), else a city whose name gives the same words whatever separates them ("Bourg Saint Maurice", `getCityOfGluedName()`), else, last, the commune of the INSEE code OpenAgenda and DATAtourisme give (`CityDto::$officialCode`, an arrondissement's read as its city's): its city written another way, else its most populated. Never one the postal code contradicts. The code follows the place's coordinates, not the town written (OpenAgenda codes "BAR LE DUC" at 55000 as Nogaro), so it never comes before a name. The aliases and `City::$officialCode` (INSEE, INS, OFS) come from `bin/console app:cities:import-official-data` (`CityOfficialDataImporter`: GeoNames' codes, geo.api.gouv.fr for France), which changes nothing else of the cities: `app:country:import` would rename them to GeoNames' current names ("Dunkirk") and change their URLs
    - Tags and categories: see `categories-tags.md`

5. **Families** (`App\Import\EventFamilyResolver`, after every batch): rows proven to be the same event share one page. Proof is a shared identity hash (`EventContentHasher::identity()`, one source: OpenAgenda's one-record-per-session) or a `CrossSourceLink` (several sources selling the same show). One member is the canonical page, the others redirect to it (`duplicateOf`, with a `DuplicateReason`; a link without a reason was made by hand and is left alone) and lend it their dates. Its page offers every ticketing site of the family, cheapest first (`App\Ticketing\EventTicketOffers`)
    - Cross-source links are written by `bin/console app:events:link-cross-source --apply` (nightly host cron, after the imports; previews without `--apply`): same resolved place, a session day in common, titles naming the same show (`App\Import\CrossSource\EventTitleComparator`), and every two events of a show agreeing, or the whole show stays unlinked. Links of events already over are kept; a link whose events no longer share a venue is taken back (the venues of linked events are scanned too). `--keep-apart=<event id>` parts a false match for good, with the other records of the event (its identity hash): the links stay, flagged `keptApart`, and no record of either side is linked to the other again. A duplicate's change purges its canonical's page, which lists its offer (`EventPageCachePurgeListener`)

## DTO/Entity Pattern

DTOs (`src/Dto/`) represent imported data before persistence. Key DTOs:

- `EventDto`, `PlaceDto`, `CityDto`, `CountryDto`

Entity factories (`src/EntityFactory/`) convert DTOs to Doctrine entities.

Entity providers (`src/EntityProvider/`) find existing entities matching DTOs.

## Key Services

- **Firewall** (`src/Import/Firewall.php`): Validates and filters event data (its spam rules are `App\Utils\SpamDetector`, folded to lower-case ASCII so accents and plurals don't slip through; comments go through them too, with a few comment-only rules, via the `NotSpamComment` constraint) (with the rest of the import-pipeline services — `Cleaner`, `EventContentHasher`, `EventChangeDetector`, `EventPublicationGuard` — in the `App\Import` namespace)
- **DoctrineEventHandler**: Main orchestrator for event persistence
