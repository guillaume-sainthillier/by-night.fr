---
paths:
    - 'src/Analytics/**'
    - 'tests/Analytics/**'
    - 'src/Command/EventsSyncVisitsCommand.php'
    - 'templates/personal-space/stats.html.twig'
    - 'assets/js/listeners/analytics.ts'
    - 'src/Utils/Utm.php'
    - 'tests/Utils/UtmTest.php'
    - 'src/Twig/UtmExtension.php'
    - 'tests/Twig/UtmExtensionTest.php'
    - 'templates/email/**'
---

# Audience and analytics

- **Audience**: self-hosted Umami (cookieless, no consent), tracker same-origin at `/a/script.js` + `/a/api/send`, routed by Traefik straight to the Umami container (not through the app); GA4 (Tag Manager, after consent) stays for the site-wide analysis. Event authors see their pages' visitors and ticketing clicks (`/espace-perso/{id}/statistiques`, `App\Analytics\EventAudienceReport`: a period of shortcuts looking back, `AudiencePeriod`, or dates picked, `AudienceQuery`; a line chart drawn server side as SVG, `AudienceChart`), copied hourly from Umami's API into `event_visit_stat` by `app:events:sync-visits` (`App\Analytics\EventVisitSync`; setup in the README). A click worth counting carries `data-analytics-event="<name>"` and its properties as `data-analytics-<prop>` (the ticketing links: `ticket-click` and `seller`, the event and property the sync reads), sent by `assets/js/listeners/analytics.ts`, the only file that knows Umami (`window.umami`): never `data-umami-*` in a template. The e-mails worth measuring (weekend selection, outing alerts, publishers' news) get their UTM parameters from `MailerManager` as the `utm` context (`App\Utils\Utm::email(<kind>, <week, change or edition>)`), and their templates tag each link with `|utm('<which link>')` (`App\Twig\UtmExtension`), a no-op in the other e-mails, so the layouts tag theirs; never on a signed URL (unsubscribe), whose signature covers the query
