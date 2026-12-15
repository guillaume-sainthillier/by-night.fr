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
- **Real-time**: Mercure hub (see `mercure.md`)
- **Error Tracking**: Sentry
- **MCP server and read API**: `symfony/mcp-bundle` + API Platform at `/mcp` and `/api` (see `mcp-api.md`)
- **Audience**: self-hosted Umami + GA4 (see `analytics.md`)

## Backend Development Workflow

After modifying PHP files, run PHPStan and the related tests on them (`vendor/bin/phpstan analyse <files>`,
`vendor/bin/phpunit <tests>`), and the full suite for broad changes. The pre-commit hook formats staged files; it runs
neither PHPStan nor PHPUnit.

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

## Topic Rules

Detailed conventions live in `.claude/rules/` and load automatically when a matching file is read. When planning or starting something new before opening such a file, read the rule first.

| Rule                 | Covers                                                             | Loads with                                                                  |
| -------------------- | ------------------------------------------------------------------ | --------------------------------------------------------------------------- |
| `mcp-api.md`         | MCP server and read API (`/mcp`, `GET /api/events`, `/api/cities`) | `src/Api`, `tests/Api`, `config/packages/mcp.yaml`, …                       |
| `analytics.md`       | Umami audience, event statistics, `data-analytics-*`, e-mail UTM   | `src/Analytics`, `assets/js/listeners/analytics.ts`, `templates/email`, …   |
| `mercure.md`         | Mercure hub, members' private channels                             | `src/Mercure`, `config/packages/mercure.yaml`, …                            |
| `testing.md`         | Foundry fixtures, functional test base classes                     | `tests`, `src/Factory`, `phpunit.xml.dist`                                  |
| `email-tests.md`     | MJML e-mails, `ext-mjml`, guarding mail tests                      | `templates/email`, `config/packages/mjml.yaml`, `tests`                     |
| `event-import.md`    | Parsers, queue, entity resolution, families, DTOs, Firewall        | `src/Parser`, `src/Import`, `src/Handler`, `src/Dto`, `src/Comparator`, …   |
| `categories-tags.md` | Tag names, `Category` enum, categorization, category pages         | `src/Enum/Category.php`, `src/Utils/TagName.php`, `src/Import/*Categor*`, … |
| `publishers.md`      | Publishers, organizer pages, feeds, incentives, news               | `src/**/Publisher*`, `src/Feed`, `src/Stats`, `templates/publisher`, …      |
| `transfers.md`       | Members' spreadsheet import / export                               | `src/Transfer`, `src/Controller/PersonalSpace/Transfer`, …                  |
| `member-emails.md`   | Outing alerts, unsubscribe links, follows, weekend selection       | `src/Outing`, `src/Follow`, `src/Digest`, `src/Enum/EmailList.php`, …       |
| `security.md`        | Voters, login return, lost login, passkeys                         | `src/Security`, `tests/Security`, `templates/security`, …                   |
| `images.md`          | Picasso images, event og:image cards                               | `src/Picture`, `config/packages/picasso.yaml`, `assets/og`, …               |
| `routing.md`         | Location-prefixed routes, redirects, 410 Gone                      | `src/Routing`, `src/App`, `src/Manager/*RedirectManager.php`, …             |
| `caching.md`         | HTTP cache, Cloudflare tags and purges, built assets, Redis        | `src/Cdn`, `src/EventListener/SharedCacheListener.php`, …                   |
| `search.md`          | Elasticsearch `event` and `place` indexes, keyword search          | `src/SearchRepository`, `src/Elasticsearch`, `src/Search`, …                |
| `frontend.md`        | TS app, modules, listeners, pages, DI, Vite, code style            | `assets`, `vite.config.ts`, `tsconfig.json`, `package.json`, …              |
| `ui-components.md`   | Tabler UX components, icons                                        | `templates`, `assets/icons`, `assets/js/icons`, …                           |
| `dates.md`           | Time zones, days of the app, date filters, the clock in tests      | `config/packages/silarhi_time.yaml`, `src/Entity/Event.php`, `src/Enum`, …  |

Applies everywhere, even outside those paths:

- **Analytics**: a click worth counting carries `data-analytics-event` / `data-analytics-*`, never `data-umami-*` in a template (see `analytics.md`).
- **Dates**: "now" comes from the clock and today from `AppCalendar`, a template formats through the filters of `silarhi/time-bundle`, never Twig's `date` (see `dates.md`).
- **Authorization** goes through the voters of `src/Security/Voter/` (see `security.md`).
- **Public pages and the session**: reading the security token makes a response private, and never read the session (e.g. `app.flashes`) without checking `app.request.hasPreviousSession` first (see `caching.md`).
- **DQL bulk updates** bypass the Doctrine listeners: they purge no CDN tag, flag no outing alert and refresh no place document (see `caching.md`, `member-emails.md`, `search.md`).
- **Values shared with the scripts**: after changing an API resource run `pnpm api:client`, after changing an `#[EnumToJs]` enum or a `#[ConstantsToJs]` class `bin/console app-js:dump`, after adding an icon `bin/console ux-icons-js:dump`, and commit the dumps (see `frontend.md`).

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
