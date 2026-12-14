# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

By Night is an event management platform for France (https://by-night.fr). It aggregates events from multiple external sources (OpenAgenda, DataTourisme, Awin partners, etc.) and provides a searchable, location-based event discovery interface.

## Tech Stack

- **Backend**: PHP 8.5, Symfony 8.2
- **Database**: MySQL 8.0 with Doctrine ORM
- **Search**: Elasticsearch 9 with FOSElasticaBundle
- **Caching**: Redis (application cache), HTTP cache headers + Cloudflare CDN
- **Message Queue**: RabbitMQ via Symfony Messenger (`symfony/amqp-messenger`, transports in `config/packages/messenger.yaml`)
- **File Storage**: S3-compatible bucket via Flysystem, exposed as `data.by-night.fr`
- **Frontend**: TypeScript (strict), Vite with `@symfony/reprise`, Bootstrap 5 + Tabler, Sass, Preact (for reactive components), Stimulus
- **Real-time**: Mercure hub (protocol 1.0, own `mercure` container, `symfony/mercure-bundle`) on the site's origin under `/.well-known/mercure` (setup in the README). Members' updates are private, published with the resource's IRI as canonical topic and the member's channel as alternate (`App\Mercure\UserChannel::update()`); a page subscribes to the channel with `{{ user_channel_hub(app.user) }}` (the hub's URL; sets the subscriber cookie once per request, as the Twig `mercure()` bridge would, which throws when asked twice). Every personal-space page listens for its jobs and toasts when one is done (`assets/js/listeners/transfer-toasts.ts`)
- **Error Tracking**: Sentry
- **MCP server and read API**: `symfony/mcp-bundle` (0.x, `config/packages/mcp.yaml`) answers AI assistants at `/mcp` (Streamable HTTP) with the tools API Platform declares (`api-platform/mcp`, part of `api-platform/core`, needs `symfony/object-mapper`; `mcp:` of an `#[ApiResource]`, answering in plain JSON, `api_platform.mcp.format`). Each tool shares its input class, its provider and its answer with a GET of the API: `search_events` = `GET /api/events` (`EventSearchInput` → `EventSearchResult`, over `SearchEvent` + `EventElasticaRepository` as the agenda searches), `get_event` = `GET /api/events/{id}` (`EventDetails`, a duplicate gives its canonical), `find_cities` = `GET /api/cities` (`CitySearchInput`, the site's city autocomplete; the tool wraps the list in `CitySearchResult`, a tool answers an object). The events are built by `App\Api\Factory\EventOutputFactory` with the URL of their page. A GET naming an `input` class reads it from its query string: `App\Api\Input\QueryInputMapper` (the tool's arguments, else the query string, cast as `#[MapQueryString]` does, then validated: 422), and `QueryInputParameterResourceMetadataCollectionFactory` lists its properties as the GET's documented query parameters (description from the docblock, schema and requirement from the types and constraints, as the tool's input schema). Nothing found: `App\Api\Provider\NotFound::answer()`, a 404 for the API, an error result the assistant reads for a tool. The server is public: its own firewall without security (`security.yaml`), the site's host only (`allowed_hosts`, the host of `APP_URL`), 60 requests a minute per IP (`McpRateLimitListener`, `limiter.mcp`), MCP sessions in files under the cache dir (a deploy drops them, clients start over). Listed in `/llms.txt`. In tests the client boots a new kernel per request: `disableReboot()` before stubbing the search (`StubsAgendaSearch`, `cities:` for the city search), and an address of its own per test (`tests/Api/McpServerTest.php`, the GETs in `tests/Api/EventSearchTest.php`)
- **Audience**: self-hosted Umami (cookieless, no consent), tracker same-origin at `/a/script.js` + `/a/api/send`, routed by Traefik straight to the Umami container (not through the app); GA4 (Tag Manager, after consent) stays for the site-wide analysis. Event authors see their pages' visitors and ticketing clicks (`/espace-perso/{id}/statistiques`, `App\Analytics\EventAudienceReport`: a period of shortcuts looking back, `AudiencePeriod`, or dates picked, `AudienceQuery`; a line chart drawn server side as SVG, `AudienceChart`), copied hourly from Umami's API into `event_visit_stat` by `app:events:sync-visits` (`App\Analytics\EventVisitSync`; setup in the README). A click worth counting carries `data-analytics-event="<name>"` and its properties as `data-analytics-<prop>` (the ticketing links: `ticket-click` and `seller`, the event and property the sync reads), sent by `assets/js/listeners/analytics.ts`, the only file that knows Umami (`window.umami`): never `data-umami-*` in a template. The e-mails worth measuring (weekend selection, outing alerts, publishers' news) get their UTM parameters from `MailerManager` as the `utm` context (`App\Utils\Utm::email(<kind>, <week, change or edition>)`), and their templates tag each link with `|utm('<which link>')` (`App\Twig\UtmExtension`), a no-op in the other e-mails, so the layouts tag theirs; never on a signed URL (unsubscribe), whose signature covers the query

## Backend Development Workflow

**Before modifying PHP files**, always check the current state of the codebase:

```bash
# Run all quality checks on the files you plan to modify
vendor/bin/phpstan analyse src/Path/To/File.php   # Check specific file(s)
vendor/bin/phpunit tests/Path/To/FileTest.php     # Run related tests
vendor/bin/php-cs-fixer fix --dry-run --diff src/Path/To/File.php  # Check formatting
```

**After modifying PHP files**, verify your changes don't introduce issues:

```bash
# 1. Fix code style (required - pre-commit hook will run this anyway)
vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php src/Path/To/File.php

# 2. Run static analysis on modified files
vendor/bin/phpstan analyse src/Path/To/File.php

# 3. Run related tests
vendor/bin/phpunit tests/Path/To/FileTest.php

# 4. For broad changes, run the full suite
vendor/bin/phpstan analyse && vendor/bin/phpunit
```

This workflow catches type errors, regressions, and style issues before they reach the pre-commit hook or CI.

## Common Commands

### Development

pnpm is the package manager: its version is pinned by `packageManager` in `package.json`, and `pnpm-workspace.yaml` lists the dependencies allowed to run install scripts (`allowBuilds`; pnpm fails the install on a new unlisted one).

```bash
# Install dependencies
composer install
pnpm install

# Build frontend assets
pnpm dev              # Development build
pnpm watch            # Watch mode
pnpm build            # Production build

# Start local services (requires Docker; compose refuses to start without BASE_IMAGE_TAG)
export BASE_IMAGE_TAG=$(cat docker/base/VERSION)
docker compose up -d
```

### Testing & Quality

```bash
# PHP Tests
vendor/bin/phpunit                                 # All tests
vendor/bin/phpunit tests/Import/FirewallTest.php   # Single test file

# JavaScript Tests (Vitest, vitest.config.ts): assets/**/*.test.ts next to the code they cover
pnpm test                                          # All tests
pnpm test assets/js/utils/plural.test.ts           # Single test file

# Static Analysis
vendor/bin/phpstan analyse                         # PHPStan (level 6)

# Code Formatting
vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.dist.php  # PHP (Symfony ruleset)
vendor/bin/twig-cs-fixer lint --fix --config=.twig-cs-fixer.php  # Twig templates
pnpm typecheck                                     # TypeScript (tsc, strict, no emit)
pnpm lint                                          # Biome (lint + format) for TypeScript and SCSS
pnpm prettier                                      # Prettier for Markdown/YAML

# Pre-commit Hook
# Husky runs lint-staged on commit, which auto-formats changed files:
# - PHP: php-cs-fixer
# - Twig: twig-cs-fixer
# - JS/JSX/TS/JSON/SCSS: biome check --write
# - MD/YAML: prettier --write
```

### Test Fixtures — Foundry

Tests build, change, query and delete their fixtures with **Zenstruck Foundry** (`src/Factory/`), not through the `EntityManager`: no `persist()`, `flush()`, `remove()`, `clear()` or `refresh()` in a test. Passing the `EntityManager` to a service the test builds by hand (or stubbing it to build a `QueryBuilder`) is fine: that is wiring, not fixtures.

Factories extend `PersistentObjectFactory` with `enable_auto_refresh_with_lazy_objects` (PHP 8.4 lazy objects): created objects are plain entities, and the persistence helpers are functions, not proxy methods (`_save()`, `_refresh()`, `_delete()` do not exist here).

```php
use App\Factory\EventFactory;
use function Zenstruck\Foundry\Persistence\delete;
use function Zenstruck\Foundry\Persistence\flush_after;
use function Zenstruck\Foundry\Persistence\refresh;
use function Zenstruck\Foundry\Persistence\save;

$event = EventFactory::createOne(['name' => 'Test']);    // persisted + flushed
$event->setName('Renamed');
save($event);                                             // persist + flush a change
refresh($event);                                          // reload from the DB
delete($event);                                           // remove + flush

EventFactory::find(['externalId' => 'x']);                // single result, read from the DB (throws if missing)
EventFactory::findBy(['email' => 'a@b.c']);               // list
EventFactory::count(['duplicateOf' => null]);             // fresh COUNT(*), ignores the unit of work
```

Instead of the `EntityManager`:

| Instead of                                                                                                                | Use                                                                                                                                                    |
| ------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `new Entity()` + `persist()` + `flush()`                                                                                  | `XFactory::createOne([...])` (add the factory in `src/Factory/` if missing)                                                                            |
| changing an entity then `$em->flush()`                                                                                    | `save($entity)`                                                                                                                                        |
| `$em->remove()` + `flush()`                                                                                               | `delete($entity)`; several in one flush: `flush_after(fn () => …)`                                                                                     |
| `$em->refresh()`, or `clear()` to read back what was written                                                              | `refresh($entity)`, or `XFactory::find([...])`, which already returns the DB state                                                                     |
| `$em->getRepository(X::class)->count()/findBy()`                                                                          | `XFactory::count()/findBy()/all()`                                                                                                                     |
| `$em->clear()` to start from an empty identity map (a query-count test, code that runs after the import loops' `clear()`) | `self::bootKernel()`: a fresh kernel has a fresh entity manager. DAMA keeps the same connection and transaction, and Foundry follows the new container |

Conventions:

- **Deleting several entities in one flush** (e.g. to exercise an `onFlush`/`postFlush` listener's de-duplication): wrap the `delete()` calls in `flush_after(fn () => …)` so they share a single flush instead of one flush each.
- **Asserting "nothing was persisted"** after code that leaves unflushed in-memory changes (e.g. a `--dry-run` command): use `Factory::count(...)`, which runs a fresh `SELECT COUNT(*)` and ignores the dirty unit of work. Don't use `find()` here: Foundry's auto-refresh throws `ObjectHasUnsavedChanges` on dirty entities.
- **Testing detached entities**: a persisting factory swaps any detached object it is given for its managed instance, which hides "A new entity was found through the relationship" errors. Build the object with `XFactory::new()->withoutPersisting()->create([...])`, then `save()` it: `save()` persists it as is (see `CountryImporterTest`).
- No trait to add: the `FoundryExtension` and DAMA `PHPUnitExtension` (`phpunit.xml.dist`) boot Foundry and wrap each test in a rolled-back transaction; `AppKernelTestCase` only boots the kernel.
- Functional tests extend `App\Tests\AppWebTestCase` (or `AppApiTestCase` for API Platform), never Symfony's `WebTestCase` directly: their client browses `https://by-night.test` (`APP_URL` in `.env.test`), the only host `SYMFONY_TRUSTED_HOSTS` accepts in `.env.test`, so absolute URLs in assertions are `https://by-night.test/…`, and those of the image bucket `https://data.by-night.test/…` (`S3_PUBLIC_URL`). No `localhost` in the tests.
- Fetch up-to-date Foundry usage from context7 (`/zenstruck/foundry`) rather than guessing the 2.x API.

### Email Tests (MJML)

Transactional emails are MJML templates (`templates/email/*.mjml.twig`) rendered in-process by the `mjml_php` renderer (`config/packages/mjml.yaml`), which requires the **`ext-mjml`** PHP extension (Rust `alekitto/mjml-php`). It is baked into the Docker image (`docker/base/`) but is **not present in a stock Homebrew PHP**.

Tests that send an email (which renders MJML) are therefore guarded with `#[RequiresPhpExtension('mjml')]` (e.g. `ContentRemovalRequestTest`, `FeedbackTest`, `ContentRemovalEventDeletionListenerTest`): they **run** wherever `ext-mjml` is installed and are **skipped** (not failed) where it is absent. CI runs them: its `PHPUnit (base image)` job (`continuous-integration.yml`) runs the suite in `docker/base`, so a broken template or mail test fails CI. To run them locally, install the extension via PIE:

```bash
pie install kcs/mjml          # builds mjml.dylib; on macOS copy it to the extension dir as mjml.so
echo "extension=mjml" > "$(php -r 'echo dirname(php_ini_loaded_file());')/conf.d/ext-mjml.ini" 2>/dev/null || true
php -m | grep mjml            # verify
```

### Event Import Pipeline

```bash
# Setup message queues
bin/console messenger:setup-transports

# Import events from a parser
bin/console app:events:import <parser-name> -vv          # changes since the parser's last run
bin/console app:events:import <parser-name> --full -vv   # whole catalogue
bin/console app:events:import <parser-name> --whole -vv  # backfill: whole catalogue, past events included

# Process queued events (the `parser` transport; workers in docker/supervisord-worker.conf)
bin/console messenger:consume parser -vv
```

### Elasticsearch

```bash
bin/console fos:elastica:populate           # Reindex all data
```

## Architecture

### Event Import Pipeline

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
    - Tags (categories and themes): a new tag is named as `App\Utils\TagName::normalize()` shows it (`TagEntityFactory`: "hip hop...." is "Hip hop"; a single word of capitals is lowered, several are kept: "SAISON DU TNT"), while `TagDto` keeps the source's name, part of the event's stored fingerprint (`EventContentHasher`). Its spellings share `TagName::key()` (accents, case, punctuation, small words and plural aside: "Concerts" is "Concert"), the provider's key and `Tag::$matchKey`, so an import or a member naming "Concerts" takes the tag "Concert". An existing tag keeps its name. The spellings found before were merged in v6.49.0 (one shot, since removed), the names without a letter refused (`TagName::isMeaningful()`); a merged tag's pages redirect to the kept one's (`MergedTag`, `TagRedirectManager`)
    - Categories (`App\Enum\Category`, stage 1 of December 2026): what an event is, 22 cases in the order the lists show them, each with its name, page name (`getLabel()`), slug, icon (an SVG of `assets/icons`), schema.org type and words. An enum, not an entity: the list moves a few times a year and every category is code anyway. A tag is mapped to the category of its events in the back office's tag page (`Tag::$category`, sorted by `Tag::$upcomingEvents`, counted nightly by `UpcomingEventCounter`; `Version20261204193443` mapped the plain names); an unmapped tag stays a theme. It replaced the five agenda types: its first five cases bear their slugs, labels and icons (`CategoryTest`), and `Category::fromQuery()` reads their former values (`?type=show`). An event has both: `Event::$sourceCategory` (the source's name, a tag, column `category_id`, still "category" in its search document and what the tag pages, counts and public templates read) and `Event::$category` (the enum, column `category_slug`): a member's choice (the form's list, the spreadsheet's "Catégorie" column, which refuses any other name, `Category::fromName()`), else what its tags are mapped to (`App\Import\EventCategoryResolver`: the source category's tag, else most themes, the enum's order between equals), else what its words name (`App\Import\CategoryGuesser`, stage 2b: `Category::getKeywords()` as whole words in its name and type, twice, and in its tags' names, once; the venue is cut out of the name, the description is not read: it names venues and festivals). Imports set it on save, once every field is set; `app:events:categorize` (nightly after `count-upcoming` over the events to come, `--all` over every one) follows the back office's mapping changes (`App\Import\EventCategorizer`: the tags by SQL, `EventRepository::findCategoryCandidates()`, then the guess, same rule, `EventCategoryResolverTest`), writes only what changed and refreshes those documents (`--reindex`: every categorized event's). A member's free-text category of before becomes a theme on their next edit. Indexed as `categorySlug` (a keyword: added to an existing index with `PUT _mapping`, then `--reindex`), the `category` filter of the API and `search_events` (`SearchEvent::$category`, replacing their agenda type); read by the structured data (`EventSchemaType`). Its pages (stage 3) are `/{location}/agenda/sortir/{slug}` (`CategorySlugRequirement`, the agenda's "univers" filter: every category with events in the search, the busiest first, each unfolding to its busiest tags mapped to none), `noindex, follow` and out of the sitemap under 4 events, as tag pages are (`TagPageIndexingPolicy`); the header menu, the footer, the location's introduction and the 404 list the eight of `Category::getMenu()`. Famille and Étudiant are audiences too (`App\Enum\Audience`, the two agenda types kept, found nightly by full text by `app:events:classify-agenda-types` into `Event::$agendaTypes`): their pages list the events of the category and those of the audience (`Category::getAudience()`). A tag mapped to a category is the category: its page 301s to the category's (filters kept, page dropped), and it is left out of the sitemap, the "Thèmes du moment" and the tags under a category

5. **Families** (`App\Import\EventFamilyResolver`, after every batch): rows proven to be the same event share one page. Proof is a shared identity hash (`EventContentHasher::identity()`, one source: OpenAgenda's one-record-per-session) or a `CrossSourceLink` (several sources selling the same show). One member is the canonical page, the others redirect to it (`duplicateOf`, with a `DuplicateReason`; a link without a reason was made by hand and is left alone) and lend it their dates. Its page offers every ticketing site of the family, cheapest first (`App\Ticketing\EventTicketOffers`)
    - Cross-source links are written by `bin/console app:events:link-cross-source --apply` (nightly host cron, after the imports; previews without `--apply`): same resolved place, a session day in common, titles naming the same show (`App\Import\CrossSource\EventTitleComparator`), and every two events of a show agreeing, or the whole show stays unlinked. Links of events already over are kept; a link whose events no longer share a venue is taken back (the venues of linked events are scanned too). `--keep-apart=<event id>` parts a false match for good, with the other records of the event (its identity hash): the links stay, flagged `keptApart`, and no record of either side is linked to the other again. A duplicate's change purges its canonical's page, which lists its offer (`EventPageCachePurgeListener`)

### Publishers

A member's event belongs to a **publisher** (`App\Entity\Publisher`: a venue, a collective, a member in their own name), not to the member: `Event::$user` is only its author, `Event::$publisher` its owner. The members who manage a publisher (`Publisher::isManagedBy()`, for now its single `owner`) and the administrators edit and delete its events (`EventVoter`). A member may run several publishers: every organizer page of the personal space is a publisher's, under `/espace-perso/organisateurs/{publisher}/…` (events, imports, exports, its page), as immobilus scopes its profiles by URL, never by session. `PublisherContextListener` (kernel.request, after the firewall) resolves `{publisher}` (404 unknown, 403 not managed, `PublisherVoter::EDIT`) into `App\App\PublisherContext` and sets it as a router context parameter, so `path('app_event_list')` stays on the same publisher without naming it; a link from outside those pages names it. On those pages the navbar shows the publisher next to the member's menu, as immobilus shows its active profile (`fragments/_header-publisher-dropdown.html.twig`): its pages, then the member's other publishers on the same page (`publisher_switch_url()`, `App\Twig\PublisherExtension`) and the creation of another one; nowhere else. The former slugless URLs (`/espace-perso/mes-soirees`, `/nouvelle-soiree`, `/imports`, `/exports`, `/page-organisateur`, `/{id}`) are the entries the site links to (`app_personal_space_*`): they lead to the member's first publisher, or to `/espace-perso/nouvelle-page-organisateur` (named after the member) when they have none, which also creates another one. Imports and exports are a publisher's (`EventImport/EventExport::$publisher`, one job at a time per member still); `Version20261022162404` gave a publisher to every member who had published, named after them. Imported events have none. Deleting the account deletes its publishers. A member deletes a publisher from its page (`app_publisher_delete`, `App\Manager\PublisherRemover`, its name typed again; not from the back office): its events move to another publisher of its owner, which takes its URL (`PublisherLegacySlug`, 301; the URLs that led to it follow), or are deleted with it; a moved event whose reference the other already uses loses it. Its imports and exports go with their files (once the transaction is committed), never while one runs. A member's only publisher can only be deleted once it has no events. Its public page is `/organisateurs/{slug}` (`PublisherController`, the slug is kept on rename), listed in the `publishers` sitemap section once it has an event to come; event cards, the event page and the JSON-LD `organizer` (with `sameAs`) show the publisher, else the author, and a member's page links to the publishers they run.

- **Its page's content** is edited by its owner at `/espace-perso/page-organisateur` (`App\Controller\PersonalSpace\PublisherController`, `PublisherType`, `PublisherVoter::EDIT`; creates the member's publisher if they have none): presentation, website, social links (`App\Enum\PublisherNetwork`, stored as `Publisher::$socialLinks` JSON by network, `PublisherSocialLinksType` refuses a link to another host), logo and cover (`publisher_image` Vich mapping, `publishers.storage`, Picasso loader of the same name). The icons of the links show next to "Organisé par" on its events (`<twig:Publisher:Links>`); `<twig:Publisher:Avatar>` shows the logo, else the initials
- **Feeds** (`App\Feed\EventFeedManager`, `PublisherFeedController`, `Location\PlaceFeedController`): a publisher's and a venue's events online as a calendar (`/organisateurs/{slug}/calendrier.ics`, `/{location}/agenda/sortir-a/{place}/calendrier.ics`, the past month kept) and as a widget its website frames (`…/widget`, `?limit=` up to 20, `?theme=dark`; `frame-ancestors *`, links open By Night through `<base target="_blank">`). Stateless, public an hour (`s-maxage`), tagged `publisher-<id>`/`place-<id>`; no purge on a new event, the hour is the delay. Their former slugs redirect to the same feed (`PublisherRedirectManager`, `PlaceRedirectManager::getPlace($slug, $location, $route)`). The owner's page gives the iframe code and the calendar; `<twig:CalendarSubscribe>` draws the Google / Apple / Outlook buttons and the address to copy
- **Incentives** (`App\Stats\PublisherProfileProvider`, over its events online: published, not folded into another): key figures (events, to come, "J'y vais" and favourites, cities), its venues and categories (the member stats queries of `EventRepository` take any base query), distinctions (`App\Enum\PublisherDistinction`, thresholds sized on the dev data for a few dozen publishers each), and for its owner only a completion card (`App\Stats\PublisherCompletion`, `App\Enum\PublisherPageStep`: logo, presentation, links, cover, an event to come, equal weights) In tests, `EventFactory`, `EventImportFactory` and `EventExportFactory` give what has a `user` that member's publisher (`PublisherFactory::forTheMember()`, pass `'publisher'` to choose), and `AppWebTestCase::organizerPath($member, 'evenements')` builds the URL of an organizer page of their first one
- **News** (`bin/console app:publishers:send-news <edition>…`, by hand or by the daily host cron, which lists the editions in order under one `--limit`): e-mails to the owners of a publisher telling what changed on the site. An edition is a case of `App\Enum\PublisherNewsEdition` (its subject and audience) and its two templates `templates/email/publisher-news/<value>.{mjml,txt}.twig` (they extend the `layout` of that directory and include `_feature.mjml.twig`). Its audience (`PublisherNewsAudience`) is the members who logged in within 6 months (the monthly news) or those who did not (a single "what changed", `2026-10-retour`), never both, among the enabled ones who did not opt out (`User::$publisherNews`, a switch on the profile shown to publishers only). Each delivery is recorded (`PublisherNewsDelivery`, one per member and edition) as soon as the e-mail left, so a run again, after a crash or with `--limit` to stay under the mail provider's daily cap, sends to the members still without it. Without `--send` it only counts; `--to=<address> --as=<member's e-mail>` previews it, recording nothing. The e-mails carry `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) to a signed URL that needs no login (`App\Security\UnsubscribeUrl`, `EmailList::PublisherNews`): a GET only asks (mailboxes' link checkers open links), a POST unsubscribes

### Members' Event Import / Export

`/espace-perso/organisateurs/{publisher}/imports` and `…/exports` (`App\Controller\PersonalSpace\Transfer\ImportController` / `ExportController`, a page each with its history fragment; `ImportVoter`/`ExportVoter` keep each job to its member, and a job is only reached on its publisher's pages; templates under `personal-space/transfers/{import,export}/`; the upload is the shared `.dropzone`, which takes what its field's `accept` allows) let a member import their events from a spreadsheet and export them; both run on a worker (`transfers` transport, `messenger-transfers` program) and their pages follow them live through the member's Mercure channel (`TransferNotifier`), reading their server-rendered fragment again on each update (`assets/js/pages/event_transfers.ts`).

- **Columns** (`App\Transfer\Sheet\EventColumn`): one list for the template, the exports and the imports, found by header (case, accents). Rows sharing an ID, or without one a "Référence externe" (`Event::$externalReference`, unique per publisher), are one event, a row per session; a row with neither is refused (it would be created twice next time). CSV (`;`, UTF-8 BOM; reads `,`/tab and Windows-1252) and XLSX through OpenSpout, 1000 rows at most
- **Check** (`EventImportChecker`, `CheckEventImport`): nothing written. Each event is read by `EventRowMapper` into what the event form would send (a new `MemberEventPublisher::createDto()`, or `EventDtoFactory` over the member's event) and judged as the form is (validator + `DoctrineEventHandler::judge()`); possible duplicates are warnings. It stores two files next to the upload in the private `transfers.storage`: the rows it kept and the rows it refused with an "Erreurs" column
- **Import** (`EventImportRunner`, `RunEventImport`): reads the check's kept rows (what was checked is what is imported; that file leaves the refused and blank rows out, so the check records each kept row's row in the member's file, `EventImport::$keptRows`, and the report names those), maps them again, saves them in batches with `MemberEventPublisher::saveImported()` (new events are the member's publisher's and drafts unless "Brouillon" says "non", their author goes). An unchanged event is skipped; a run again (resumed after a crash) finds its events by ID/reference. A column the file lacks is left alone; an empty "Image (URL)" keeps the picture, one of our data host's (an export's) too
- **Export** (`EventExporter`, `RunEventExport`): the member's events of a scope, as the import's columns (CSV/XLSX, so export → edit → import updates them) or as a calendar (ICS, `EventCalendarWriter`)
- A member runs one job at a time; starting an import is a conditional UPDATE (`EventImportRepository::transition()`). `app:transfers:cleanup` (daily host cron) fails the jobs stuck for 2 h and deletes those older than 30 days with their files

### Outing Alerts

The members going to an event or keeping it as a favourite (`UserEvent`) are e-mailed when its dates, venue or status change (`App\Outing`). `OutingChangeListener` only flags the event (`Event::$flaggedForAlertAt`, moved to each change's time, written by the same UPDATE; hiding it or publishing it again flags it too); `app:outing-alerts:send` (host cron, four times a day, see the README) runs `OutingChangeNotifier::sendFlagged()`: the events flagged before the run started (strictly: the flag keeps whole seconds), 500 at a time, are compared to what each follower knows (`UserEvent::$knownState`, `OutingChanges`), then unflagged, unless a change came meanwhile, a follower already heard of the event today (one alert a day: told by the next day's first run) or an e-mail could not leave (tried again by the next run). An address the mailer refuses (a legacy "First Last@domain") is skipped and listed by the command, its follower knowing the event as it is, as when the alerts are off. Each alert records `knownState` and `alertedAt` as soon as it left, so a run again sends nothing twice; a lock keeps two runs apart. A DQL bulk update flags nothing

### Unsubscribe links

Each list of e-mails a member gets until they ask to stop is a case of `App\Enum\EmailList` (weekend selection, follow alerts, outing alerts, publishers' news: its wording, its switch on `User`). Its e-mails carry `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) to a link `App\Security\UnsubscribeUrl` signs for a year, which needs no login; `App\Controller\UnsubscribeController` answers all four (each list keeps the path of its links already sent): a GET only asks (mail scanners open every link), a POST unsubscribes, and the mailbox's one-click POST gets an empty 200

### Follows

A member follows a publisher or a venue (`App\Entity\Follow`, one of the two set; the "Suivre" button `<twig:FollowButton>` on their pages, `assets/js/listeners/follow.ts`, `PUT /api/publishers/{id}/follow` / `/api/places/{id}/follow` with `{following}`; a visitor logs in first and comes back with `#suivre`) and hears by e-mail of its new events (`App\Follow`). An event is new from `Event::$publishedAt`, stamped by `stampPublication()` (on persist and update) when it is first saved online, kept when put back to a draft and online again; the events online before were given their creation (`Version20261126092535`), so an empty one is never online. `app:follows:send-alerts` (host cron, daily, see the README) queues one `SendFollowAlert` per member following someone, not told today, with `User::$followAlerts` and a deliverable address; `FollowAlertSender` lists the events online since `User::$followAlertsSentAt` and after the member followed their publisher or venue, still to come, not drafts nor duplicates (`EventRepository::findPublishedForFollowers()`, one query per kind), 12 at most and the others counted, then moves `followAlertsSentAt` to the run's time, e-mail or not. The e-mail carries `List-Unsubscribe` to a signed URL (`UnsubscribeUrl`, `EmailList::FollowAlerts`) that turns the alerts off and keeps the follows. "Mes abonnements" (`/espace-perso/abonnements`) lists them

### Weekend Selection

The members who ask for it on their profile (`User::$weekendDigest`, with their city) get each Thursday the weekend's best events of their city (`App\Digest`). `app:digest:send` (host cron, Thursday 6:30 UTC, see the README) runs `WeekendDigestScheduler`: one `SendWeekendDigest` message per member not yet sent the week's (`async` transport). `WeekendDigestSender` sends it once a week at most (`User::$weekendDigestSentWeek`, the ISO week) and not when the city has fewer than 3 events; `WeekendDigestSelector` takes what the city's agenda lists for the weekend (Elasticsearch, 500 at most), then the events with a picture and the most followed first, leaving out drafts, duplicates and the events cancelled, postponed, rescheduled or moved online (`EventRepository::findMostFollowedAmong()`). The e-mail carries `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) to a signed URL that needs no login (`UnsubscribeUrl`, `EmailList::WeekendDigest`). This e-mail and the outing alerts skip the addresses that would not reach the member (made up for a former Twitter or Facebook login, or not logged in since 2018): `User::hasDeliverableEmail()`, the same check in the recipients' query (`UserRepository::andWhereDeliverableEmail()`); the publishers' news unsubscribed those members once instead (`Version20261024101431`)

### DTO/Entity Pattern

DTOs (`src/Dto/`) represent imported data before persistence. Key DTOs:

- `EventDto`, `PlaceDto`, `CityDto`, `CountryDto`

Entity factories (`src/EntityFactory/`) convert DTOs to Doctrine entities.

Entity providers (`src/EntityProvider/`) find existing entities matching DTOs.

### Key Services

- **Firewall** (`src/Import/Firewall.php`): Validates and filters event data (its spam rules are `App\Utils\SpamDetector`, folded to lower-case ASCII so accents and plurals don't slip through; comments go through them too, with a few comment-only rules, via the `NotSpamComment` constraint) (with the rest of the import-pipeline services — `Cleaner`, `EventContentHasher`, `EventChangeDetector`, `EventPublicationGuard` — in the `App\Import` namespace)
- **DoctrineEventHandler**: Main orchestrator for event persistence
- **Voters** (`src/Security/Voter/`, `silarhi/voter-bundle`): one private method per rule, marked `#[Grants(self::EDIT)]`, whose `$subject` type tells what it votes on (none: a null subject only); no `supports()` nor `match`. The members' voters extend `AbstractMemberVoter`, which denies a visitor and hands the rules the `User`; `EventVoter` reads the token itself, a published event being public. PHPStan's dead-code detector and Rector's dead-code set know about these methods (`phpstan.dist.neon`, `rector.php`)
- **Login return** (`src/Security/LoginTargetPath.php`): a "log in to…" link passes `?_target_path=` (a local path, optionally with a fragment) to the login, sign-up or social login, which keep it in the firewall's target-path session entry and lead back to it. `#participer` makes the event page record the "J'y vais" clicked before the login (`assets/js/listeners/like.ts`)
- **Login gone during a script's request** (`src/Security/LoginNeededListener.php`): a request sent with `X-Requested-With` that the firewall would send to the login (a visitor, a member logged in by the remember-me cookie only where the full login is needed: an expired session, a logout in another tab) answers a 401 `X-Login-Needed` `{"loginNeeded": true}` instead of the redirect, which `fetch()` would follow to the login page's HTML. `assets/js/utils/http.ts` tells the page (`app:login-needed`) and `assets/js/modules/relogin.ts` offers once to log in again in a new tab, leading back to the page with `?fromRelogin` (`_target_path`), which tells the page that opened it and closes: the page and what was typed in it stay
- **Login by passkey** (`src/Security/Passkey/`): a passkey verified on the device logs in without the password nor a second factor, through the `webauthn` authenticator of the main firewall (`/login/passkey/options`, `/login/passkey`; its `WebauthnToken` is not one of scheb's `security_tokens`), and is remembered as the login form is (`PasskeyRememberMeListener` turns on the remember-me badge: `passkeyLogin()` posts no `_remember_me`), on `PasskeyCredentialRepository` / `PasskeyUserEntityRepository` over `WebauthnKey`. The login page offers the passkeys in the autofill of its e-mail field and a button (`<twig:Auth:PasskeyLogin>`, `passkeyLogin()` of `@silarhi/app-js`). New passkeys are discoverable (`PasskeyCreationOptionsFactory`), registered under `User::$webauthnUserHandle` (16 random bytes in hex; the members whose passkeys predate it keep their id until their last passkey is gone). The passkeys stay the second factor of jbtronics/2fa-webauthn
- **Images**: Handled by the `silarhi/picasso-bundle` (`config/packages/picasso.yaml` — Glide transformer, blur placeholders, thumbnails cached in `thumbs.storage`). Render images with the `<twig:Picasso:Image>` component; per-entity picture services live in `src/Picture/` (e.g. `EventProfilePicture`, `UserProfilePicture`). An event page's og:image is its card (`App\Picture\EventCard`, served by `Location\EventCardController` next to the page, `/{location}/soiree/{slug}--{id}/og-image.jpg?v=<hash>`): poster, name, date, hours and venue drawn with Imagick on `assets/og/event.png`, the fixed layer `pnpm og-image` renders from `design/og/event.html` (with the site's default image, `assets/images/og-image.jpg`). A card (a ~60 KB JPEG) is drawn on first request into `og.storage` (private, the `og/` prefix of the bucket: `<id>/<hash>.jpg`) and streamed by that route; `?v=` changes with what it shows (that URL is cached a year, another version 302s to it), the former file is deleted when the next is drawn, and `EventCardRemovalListener` deletes an event's folder with it (not a DQL bulk delete)

### Routing

Routes are location-prefixed (e.g., `/toulouse`, the location page and its agenda, then `/toulouse/2`; `/toulouse/agenda/sortir/concert`; `/toulouse/` and the former `/toulouse/agenda` 301 to `/toulouse`). `AppContextListener` (`src/EventListener/AppContextListener.php`, on `kernel.request`) resolves the `{location}` parameter to a `Location` value object containing City/Country context and stores it in `App\App\AppContext`. Countries and cities share that segment (`/france`, `/toulouse`): a country's slug comes first (`App\App\CountrySlugs`, read once per request), no city takes one (`CitySlugHandler`, Gedmo), and the former `/c--france/…` URLs 301 in one hop (`LegacyCountryUrlListener`, before the router). A URL carrying the front controller (`/index.php/paris/…`, `/index.php`) 301s to the same URL without it, query string kept (`docker/Caddyfile`, before `php_server`; 308 for a form posted there): Caddy's `php_server` runs `index.php` for it and Symfony would take `/index.php` for the base URL of every URL the page writes, its canonical included. The cities of a country flagged `Country::$prefixesCities` (Switzerland, Belgium, Monaco) live under it: their slug holds the country's (`suisse/geneve`, `{location}` accepts one prefix, see `App\Routing\LocationRequirement`), and their former slugs (`city_legacy_slug`) redirect in one hop (`CityMovedException`, `MovedCityListener`). Routes without a `{location}` parameter take the city a logged-in member chose on their profile (`User::$city`, looked up by `AppContext` only when a page reads the location), else have none.

Deleted pages answer **410 Gone** (`error410.html.twig`, logged at `info`, so out of Sentry, unlike the 404s of broken links): an event, a member, a publisher or a venue recorded in `deleted_page` (`DeletedPage`: kind + identifier, an id for events and members, a slug for publishers, `<location slug>/<slug>` for a venue) by `DeletedPageListener` on every flush that deletes one, looked up by `EventRedirectManager`, `UserRedirectManager`, `PublisherController` and `PlaceRedirectManager`. The events and members deleted before were recorded by `Version20261025120725` from the gaps of their ids (MySQL never gives an id again), undated; the publishers and venues deleted before answer as before (404, a venue's agenda its location's page). A former slug that redirects (`PublisherLegacySlug`, `place_legacy_slug`) is looked up first. The listings of `/unknown` are gone too (`AppContextListener`). So is an agenda page past its last one (`AgendaController`: its events are over; it redirected to the last page, which kept bingbot asking for page 140 of small towns), and an agenda is indexed up to its 5th page (`noindex, follow` after: the search engines sent next to no visit there).

### Caching

- HTTP cache headers via the `Symfony\Component\HttpKernel\Attribute\Cache` attribute on controllers (e.g. `src/Controller/Location/EventController.php`): public pages use `#[Cache(maxage: 0, smaxage: …, public: true)]`, shared by Cloudflare, never kept by the browser (it would outlive a login). Reading the security token (`app.user`, `getUser()`, `is_granted()`) marks the session as used, which makes Symfony turn the response private; `SharedCacheListener` undoes that for visitors without a session or `REMEMBERME` cookie, so members always get private pages. Cloudflare only caches HTML through a cache rule that must bypass requests carrying either cookie. Never read the session (e.g. `app.flashes`) without checking `app.request.hasPreviousSession` first
- Event pages (`src/Cdn/EventPageCache.php`) stay in Cloudflare a day (a week once ended, never past the midnight an upcoming event ends) and carry `Cache-Tag: event,event-<id>,place-<id>,publisher-<id>`. `EventPageCachePurgeListener` purges an event's tag when a flush changes the event, its sessions, comments or participants, its place's address, or its publisher's name, logo, website or social links (one `PurgeCdnCacheTags` message of up to 100 tags per flush; `PurgeCdnCacheTagsHandler` packs consecutive messages into requests of 100 distinct tags); DQL bulk updates purge nothing. An imported event whose new picture is still to download is purged once, by the download's flush (`EventImageDownloadScheduler::defersPagePurge()`, `DownloadEventImages::$pageEventIds`), even when the picture does not change `bin/console app:cdn:purge-events` drops every event page in one API call (after a release that changes the event template)
- Built assets ship inside the Docker image (`public/build`, `public/bundles`). Production mounts the external volume `by-nightfr_assets` on `/app/public/build` of `app` and `app-images`; `deploy.sh` fills it from the new image right after the pull (see README), so every release's hashed files accumulate next to the current ones and old tabs or sent emails keep resolving; nothing prunes that volume. Caddy (`docker/Caddyfile`) serves `/build/*` and `/bundles/*` same-origin with one-year `immutable` headers, cached by Cloudflare. There is no separate asset host: `asset()` yields paths, so anything that needs an absolute URL (og:image, JSON-LD, emails) wraps it in `absolute_url()` / `UrlHelper`
- Redis for application caching (`$memoryCache` in `config/services.yaml`, bound to the `redis.app_cache_pool` pool)
- CDN purge (`src/Cdn/CloudflareCdnPurger.php`: files, tags or prefixes, 100 per call, throttled per Cloudflare quota: `cloudflare_purge` 5 tag/prefix requests a minute, `cloudflare_purge_files` 8 URL requests a second; the `PurgeCdnCache*` messages ride their own `cdn` transport and worker, since the Cloudflare throttle holds it up to 12 s per request) and thumbnail cleanup when an image is deleted or replaced, via the `PurgeCdnCacheUrl` (the original on the data host) / `RemoveImageThumbnails` messages dispatched by `src/EventListener/ImageListener.php`. `RemoveImageThumbnailsHandler` deletes the thumbnails from `thumbs.storage`, then queues a `PurgeCdnCachePrefix` for `by-night.fr/p/image/glide/vich/<path>/`, since Cloudflare keeps thumbnails a year. `tests/EventListener/ImageRemovalTest.php` runs the whole chain

### Search

Elasticsearch indexes defined in `config/packages/fos_elastica.yaml`:

- `event` index with French language analyzers
- Async document persistence via Symfony Messenger
- Keywords (`/recherche`, the agenda's `?term=`, the header search): `EventElasticaRepository::createKeywordsQuery()`, every word required but the stop words (`french_stop`, search side only), found as typed across the fields naming the event first, then inflected, in a theme, in the description, and with a typo in the name last (`Fuzzy`: never on the first letter). Ties go by the next date; the header search also matches the beginnings of words (`name.autocomplete`). `/recherche` and the header search take the page's `?city=` slug, whose events and those around score up to ×3. The nightly audiences keep their own query (`createTypeKeywordsQuery()`)
- `place` index: the venues with a page (`Place::isSearchable()`: a city or a country), those without events to come too, for `/recherche` ("Les lieux") and the header search (`PlaceElasticaRepository`: every word but the stop words and single letters, across name, town, postal code and street, apostrophes read as spaces; a venue named exactly as typed first, `name.exact`; then the venues with events to come and those around the page's city). Its analyzers keep the names production's index was created with (`text_analyzer`, `autocomplete_index`, `text_search`): a change of their definition is applied in place (close, `_settings`, open, `_mapping` for a new field, `_update_by_query`), the code of both versions then works against it. Paged by id ranges (`PlacePagerProvider`). The SQL writes that bypass its listener refresh it themselves (`App\Elasticsearch\PlaceDocuments`): the nightly counts (`UpcomingEventCounter`, the count ranks a venue) and `app:places:remove-eventless`. A first populate needs the index created first (`fos:elastica:reset --index=place`): `PopulateListener` sets the refresh interval of an existing index
- A change of the mapping or the analyzers needs `bin/console fos:elastica:populate --index=event` (the index is recreated: about 15 min of partial results, and the queries naming a new analyzer fail until it starts)

## Frontend Architecture

### JavaScript Application Structure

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

- TypeScript (`tsconfig.json`): `strict`, no `any`, no `@ts-ignore`; untyped third-party code gets a narrow shim in `assets/types/` (`declare module`). No jQuery: AJAX goes through `@silarhi/app-js/http`'s helpers (`getHtml`, `sendJson`, `postForm`, `request`), imported from `assets/js/utils/http.ts`, which sends `X-Requested-With` as the server expects and fails on an answer outside 2xx with an `HttpError` (`statusOf()`, `errorBody()`); `postForm()` sends the form as multipart, files included. The API Platform operations are called through the functions of `assets/js/api/generated.ts` instead, one per operation named after its `name` (`api_event_participation` is `apiEventParticipation(id, { going })`, `apiSearch({ q, city })`), their parameters, bodies and answers typed (`Search`, `City`…, never a type written by hand for an answer). They send through `assets/js/api/fetcher.ts`: `request()` of `assets/js/utils/http.ts` (same `X-Requested-With`, `HttpError` and lost-login prompt), in plain JSON (a collection is a list), resolving to the body, `undefined` when the answer is not JSON (a page a redirect leads to). An optional query parameter is passed as `undefined`, never `null` (sent as "null"). orval generates that file from API Platform's OpenAPI description with `pnpm api:client` (`scripts/api-client.mjs`, which keeps only the JSON format and marks required the properties of the answers that cannot be null: API Platform lists only those with a constraint): run it after changing an API resource and commit it (CI runs `pnpm api:client --check`). Tests mock `@/js/api/generated`. The autocompletes and tags fields take a `search(query)` (`(q) => apiCities({ q })`), not a URL. A caller keeps its own error UI and says what failed, `getFailureMessage(error)` says why (no connection, the site down behind its proxy, the error status); an aborted request (`isAbortError()`) is no failure. A search sent as the user types goes through `createLatestRequest()` (`assets/js/utils/latestRequest.ts`): a new request aborts the previous one, which settles with the newest answer. Tests pass their plain-object doubles through `fake<T>()` (`assets/js/test/fake.ts`) and connect a listener with `connectListener()` of `@silarhi/app-js/testing` (`connectListenerWithoutCleanup()` where it leaves nothing to clean up), never with its own `connect()`. The generic listeners come from `@silarhi/app-js/listeners`, registered in `app.ts` with their options (OTP autosubmit, password toggle, passkeys); `setHiddenClass('d-none')` there makes app-js hide with Bootstrap's class
- URLs come from the router (`symfony/ux-router`): `path()` of `assets/js/router.ts`, as in Twig, typed with the route names and parameters, never a URL handed over in a `data-*` attribute nor a placeholder replaced (`__QUERY__`). Query parameters go in `_query` (`path('app_search_index', { _query: { q } })`). A route is exposed by its `expose` option (`options: ['expose' => true]`); an API Platform operation is not, the API client names it by its path. The dump (`assets/js/routes/`) is committed like the icons' and written on every cache rebuild, or with `bin/console ux:router:warm-cache` (CI fails when it is stale); prod dumps to `var/routes` instead. A link or a form that works without JS keeps its `href` / `action`, and a URL the server chooses (the next page of a list, a variant of a template) stays in the markup
- The PHP values the scripts share come from `silarhi/app-js-bundle`'s dumps, never copied by hand: an enum marked `#[EnumToJs]` is `assets/js/enums/<Enum>.ts` (`EventBulkAction.Delete`), the public constants of a class marked `#[ConstantsToJs]` are `assets/js/constants/<Class>.ts` (`SearchEvent::MAX_RANGE`, the messages' minimum length). Committed like the routes: run `bin/console app-js:dump` (enums, constants, form shapes) after changing one (CI runs it with `--check --strict`); a class `config/services.yaml` excludes is listed in `constants.paths` of `config/packages/silarhi_app_js.yaml`
- Generic Tabler markup comes from `silarhi/tabler-ux-components` (`<twig:Tabler:Empty>`, `Alert`, `Badge`, `Card`, `Modal`…, https://tabler-ux-components.silarhi.dev), composed with their sub-components (`<twig:Tabler:Empty:Title>`); its `icon` props take the UX Icons names (`lucide:bell`). The empty states use it; the rest of the templates still write the Tabler classes by hand: move them over as they are touched. A link that navigates stays `<a class="btn">`: `Tabler:Button` gives every link `role="button"`, right for the links that open a modal (`modal`) but not for the others. A card whose content defines Twig blocks (`layouts/simple.html.twig`) stays hand-written too: blocks inside a component's content are the component's, a child template could no longer override them The app's own components (`templates/components/`) are the domain ones (`Event:Card`, `Publisher:Avatar`…)
- Icons are the SVG files of `assets/icons/`, rendered by `<twig:Tabler:Icon>` (silarhi/tabler-ux-components) in Twig and, in TypeScript, from the dump `silarhi/ux-icons-js-bundle` writes into `assets/js/icons/index.js` with the `ux_icons` attributes, on every cache rebuild or with `bin/console ux-icons-js:dump` (`lucide:trash-2` is `LucideTrash2Icon`): `renderIcon()` of `@silarhi/ux-icons-js` for HTML strings, `UXIcon` of `@silarhi/ux-icons-js/preact` in the Preact components, never drawn by hand. The dump is committed, so the frontend builds without PHP: commit it again after adding an SVG or changing `ux_icons` (prod dumps to `var/icons` instead, see `config/packages/silarhi_ux_icons_js.yaml`). A `class` replaces the configured `icon` class, as in Twig
- Biome (`biome.json`) lints and formats TypeScript and SCSS: 120 char width, single quotes, 4 space indent, no semicolons. `noImportantStyles` and `noDescendingSpecificity` are off (the `!important` are deliberate Bootstrap/Tabler overrides), `noUnknownFunction` is off for SCSS (Sass functions)
- Prettier only for Markdown and YAML

## Key Directories

### Backend

- `src/Parser/` - Event data parsers for external sources
- `src/Handler/` - Business logic handlers (DoctrineEventHandler, EventHandler)
- `src/Import/` - Import-pipeline domain services (Firewall, Cleaner, content hashing, dedup)
- `src/MessageHandler/` - Messenger handlers (EventBatchHandler consumes the `parser` transport in batches)
- `src/Dto/` - Data transfer objects for import pipeline
- `src/EntityFactory/` - DTO to Entity conversion
- `src/EntityProvider/` - Entity lookup services
- `src/Comparator/` - Entity matching logic
- `src/Controller/Location/` - Location-scoped controllers (agenda, events)
- `config/packages/` - Bundle configuration

### Frontend

- `assets/js/app.ts` - Main application entry point
- `assets/types/` - Type shims for untyped third-party code
- `assets/js/pages/` - Page-specific entry points (agenda, event_details, etc.)
- `assets/js/modules/` - One-time modules run at boot
- `assets/js/listeners/` - Per-element listeners, connected on every mount
- `assets/controllers/` - Stimulus controllers
- `assets/js/services/` - Service classes
- `assets/js/services/ui/` - Heavy third-party widgets (datepicker, selects, wysiwyg, ...) loaded only where needed
- `assets/js/components/` - Reusable UI components (Widgets, CommentApp, etc.)
- `assets/js/utils/` - Utility functions (DOM helpers, CSS helpers, etc.)
- `assets/scss/` - Sass stylesheets
