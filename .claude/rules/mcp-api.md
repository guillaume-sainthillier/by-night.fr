---
paths:
    - 'src/Api/**'
    - 'tests/Api/**'
    - 'config/packages/mcp.yaml'
    - 'config/packages/api_platform.yaml'
    - 'src/EventListener/McpRateLimitListener.php'
    - 'tests/EventListener/McpRateLimitListenerTest.php'
    - 'tests/Controller/Location/StubsAgendaSearch.php'
---

# MCP server and read API

- **MCP server and read API**: `symfony/mcp-bundle` (0.x, `config/packages/mcp.yaml`) answers AI assistants at `/mcp` (Streamable HTTP) with the tools API Platform declares (`api-platform/mcp`, part of `api-platform/core`, needs `symfony/object-mapper`; `mcp:` of an `#[ApiResource]`, answering in plain JSON, `api_platform.mcp.format`). Each tool shares its input class, its provider and its answer with a GET of the API: `search_events` = `GET /api/events` (`EventSearchInput` → `EventSearchResult`, over `SearchEvent` + `EventElasticaRepository` as the agenda searches), `get_event` = `GET /api/events/{id}` (`EventDetails`, a duplicate gives its canonical), `find_cities` = `GET /api/cities` (`CitySearchInput`, the site's city autocomplete; the tool wraps the list in `CitySearchResult`, a tool answers an object). The events are built by `App\Api\Factory\EventOutputFactory` with the URL of their page. A GET naming an `input` class reads it from its query string: `App\Api\Input\QueryInputMapper` (the tool's arguments, else the query string, cast as `#[MapQueryString]` does, then validated: 422), and `QueryInputParameterResourceMetadataCollectionFactory` lists its properties as the GET's documented query parameters (description from the docblock, schema and requirement from the types and constraints, as the tool's input schema). Nothing found: `App\Api\Provider\NotFound::answer()`, a 404 for the API, an error result the assistant reads for a tool. The server is public: its own firewall without security (`security.yaml`), the site's host only (`allowed_hosts`, the host of `APP_URL`), 60 requests a minute per IP (`McpRateLimitListener`, `limiter.mcp`), MCP sessions in files under the cache dir (a deploy drops them, clients start over). Listed in `/llms.txt`. In tests the client boots a new kernel per request: `disableReboot()` before stubbing the search (`StubsAgendaSearch`, `cities:` for the city search), and an address of its own per test (`tests/Api/McpServerTest.php`, the GETs in `tests/Api/EventSearchTest.php`)
