---
paths:
    - 'src/Routing/**'
    - 'tests/Routing/**'
    - 'src/App/**'
    - 'tests/App/**'
    - 'src/EventListener/AppContextListener.php'
    - 'tests/EventListener/AppContextListener*'
    - 'src/EventListener/LegacyCountryUrlListener.php'
    - 'src/EventListener/MovedCityListener.php'
    - 'src/Doctrine/Sluggable/**'
    - 'src/Doctrine/EventListener/DeletedPageListener.php'
    - 'src/Entity/DeletedPage.php'
    - 'src/Manager/*RedirectManager.php'
    - 'src/Controller/Location/AgendaController.php'
    - 'templates/bundles/TwigBundle/Exception/**'
    - 'docker/Caddyfile'
---

# Routing

Routes are location-prefixed (e.g., `/toulouse`, the location page and its agenda, then `/toulouse/2`; `/toulouse/agenda/sortir/concert`; `/toulouse/` and the former `/toulouse/agenda` 301 to `/toulouse`). `AppContextListener` (`src/EventListener/AppContextListener.php`, on `kernel.request`) resolves the `{location}` parameter to a `Location` value object containing City/Country context and stores it in `App\App\AppContext`. Countries and cities share that segment (`/france`, `/toulouse`): a country's slug comes first (`App\App\CountrySlugs`, read once per request), no city takes one (`CitySlugHandler`, Gedmo), and the former `/c--france/…` URLs 301 in one hop (`LegacyCountryUrlListener`, before the router). A URL carrying the front controller (`/index.php/paris/…`, `/index.php`) 301s to the same URL without it, query string kept (`docker/Caddyfile`, before `php_server`; 308 for a form posted there): Caddy's `php_server` runs `index.php` for it and Symfony would take `/index.php` for the base URL of every URL the page writes, its canonical included. The cities of a country flagged `Country::$prefixesCities` (Switzerland, Belgium, Monaco) live under it: their slug holds the country's (`suisse/geneve`, `{location}` accepts one prefix, see `App\Routing\LocationRequirement`), and their former slugs (`city_legacy_slug`) redirect in one hop (`CityMovedException`, `MovedCityListener`). Routes without a `{location}` parameter take the city a logged-in member chose on their profile (`User::$city`, looked up by `AppContext` only when a page reads the location), else have none.

Deleted pages answer **410 Gone** (`error410.html.twig`, logged at `info`, so out of Sentry, unlike the 404s of broken links): an event, a member, a publisher or a venue recorded in `deleted_page` (`DeletedPage`: kind + identifier, an id for events and members, a slug for publishers, `<location slug>/<slug>` for a venue) by `DeletedPageListener` on every flush that deletes one, looked up by `EventRedirectManager`, `UserRedirectManager`, `PublisherController` and `PlaceRedirectManager`. The events and members deleted before were recorded by `Version20261025120725` from the gaps of their ids (MySQL never gives an id again), undated; the publishers and venues deleted before answer as before (404, a venue's agenda its location's page). A former slug that redirects (`PublisherLegacySlug`, `place_legacy_slug`) is looked up first. The listings of `/unknown` are gone too (`AppContextListener`). So is an agenda page past its last one (`AgendaController`: its events are over; it redirected to the last page, which kept bingbot asking for page 140 of small towns), and an agenda is indexed up to its 5th page (`noindex, follow` after: the search engines sent next to no visit there).
