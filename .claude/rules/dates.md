---
paths:
    - 'config/packages/silarhi_time.yaml'
    - '.twig-cs-fixer.php'
    - 'phpstan.dist.neon'
    - 'phpunit.xml.dist'
    - 'src/Entity/Event.php'
    - 'src/Enum/*Period.php'
    - 'src/Enum/*Distinction.php'
    - 'src/Enum/DateRangePreset.php'
    - 'src/Analytics/AudienceQuery.php'
    - 'src/Import/SessionHorizon.php'
    - 'src/Utils/NextSessionLabel.php'
---

# Dates

Through `silarhi/time-bundle` (`config/packages/silarhi_time.yaml`, app zone Europe/Paris, docs at https://time-bundle.silarhi.dev). The days of an event and its sessions (`date` columns) are calendar values: `calendar_format_date` in Twig, never converted; an instant a member reads (`createdAt`, a passkey's use) `user_format_*`; machines read RFC 3339 (`iso_datetime`). The template formats are named in the configuration (`full`, `weekday`…); a day for a machine or to compare two days is `|iso_date` (`2026-12-11`); Twig's `date`/`format_date` filters and a date read from the system clock (`date()`, `'today'|…`) are refused by twig-cs-fixer (the bundle's `TimeStandard`). "Now" comes from the clock, today from `AppCalendar::today()` (the day in Paris, whatever the php.ini), an instant against the start of a day from `AppCalendar::startOfDay()`; PHPStan refuses the system clock, a zone named in `src/` and a zone-less `IntlDateFormatter` (`silarhiTime.*`). The suite runs in `Pacific/Kiritimati` (`phpunit.xml.dist`): a fixture that means a day of the app takes it from `AppCalendar::today()`, not `new DateTimeImmutable('today')`. Where nothing is injected (`Event::getSessionFor()` and its siblings, the enums of periods and distinctions, `AudienceQuery`, `NextSessionLabel`, `SessionHorizon`) and `new Event()`, which starts on today, today is `AppCalendar::get()->today()`, the kernel's calendar as `Clock::get()` gives now. Every test has one, a `TestCase` too: `TimeZoneExtension` (`phpunit.xml.dist`) reads it from the configuration of the kernel and sets it on Symfony's clock, so `mockTime()` moves it
