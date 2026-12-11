# Testing

By Night has two test suites: PHPUnit for the PHP code (`tests/`) and Vitest for the TypeScript code
(`assets/**/*.test.ts`, next to the code they cover). CLAUDE.md says how a test builds its fixtures (Foundry, never the
`EntityManager`); this file says how to run the suites.

## PHPUnit

```bash
vendor/bin/phpunit                                   # the whole suite
vendor/bin/phpunit tests/Import/FirewallTest.php     # one file
vendor/bin/phpunit --filter testTheMergeNeedsAValidToken
```

### The database

The tests run on SQLite (`DATABASE_URL` in `.env.test`: `var/data_test.db`). The file is created once and kept:

```bash
bin/console doctrine:schema:create --env=test
```

After a change of a mapping, update it, or the tests fail on a missing column:

```bash
bin/console doctrine:schema:update --force --env=test
```

Each test runs in a transaction that is rolled back at its end (`DAMA\DoctrineTestBundle`, enabled in
`phpunit.xml.dist` with Foundry's extension): no test sees the rows of another, and nothing needs to be cleaned up. Two
runs of the suite at the same time on the same file fail with "database is locked": give the second one its own file,
`DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_test_<name>.db"`, after `doctrine:schema:create` on it.

### The base classes

- `App\Tests\AppKernelTestCase`: boots the kernel, for services and repositories.
- `App\Tests\AppWebTestCase`: a client browsing `https://by-night.test` (`APP_URL`), the only host
  `SYMFONY_TRUSTED_HOSTS` accepts in `.env.test`. `organizerPath()` builds the URL of an organizer page.
- `App\Tests\AppApiTestCase`: the same for API Platform's client.
- `PHPUnit\Framework\TestCase`: for a class that needs no container.

The client boots a new kernel on each request: a test that keeps a stub or an in-memory counter (a rate limiter) between
two requests calls `$client->disableReboot()` first.

### The clock

The code reads the time from the clock: `Psr\Clock\ClockInterface` in the services, `Symfony\Component\Clock\now()` in
the entities, enums and static helpers. A test freezes it with `ClockSensitiveTrait::mockTime()`, or builds a service
with a `MockClock`. The tests run in the time zone of the machine (UTC in CI and on a stock PHP), production in
Europe/Paris (`docker/php.ini`).

### The e-mails

The e-mails are MJML templates rendered by the `ext-mjml` PHP extension. A test that sends one is marked
`#[RequiresPhpExtension('mjml')]`: it is skipped where the extension is missing (a stock Homebrew PHP) and runs in CI.
CLAUDE.md says how to install it.

### In CI

The `PHPUnit (base image)` job of `.github/workflows/continuous-integration.yml` runs the suite in the runtime base image
(`docker/base`), which has `pdo_sqlite` and `ext-mjml`, after `doctrine:schema:create --env=test`.

## Vitest

```bash
pnpm test                                            # the whole suite
pnpm test assets/js/utils/plural.test.ts             # one file
```

The tests mock the API client (`@/js/api/generated`), pass their plain-object doubles through `fake<T>()`
(`assets/js/test/fake.ts`) and connect a listener with `connectListener()` of `@silarhi/app-js/testing`.

## Development data

`src/DataFixtures/AppFixtures.php` fills a development database with Foundry's factories (`src/Factory/`):

```bash
bin/console doctrine:fixtures:load
```
