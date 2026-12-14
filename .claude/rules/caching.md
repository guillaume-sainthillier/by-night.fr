---
paths:
    - 'src/Cdn/**'
    - 'tests/Cdn/**'
    - 'src/EventListener/SharedCacheListener.php'
    - 'src/EventListener/ImageListener.php'
    - 'src/Doctrine/EventListener/EventPageCachePurgeListener.php'
    - 'src/Message/PurgeCdn*'
    - 'src/MessageHandler/PurgeCdn*'
    - 'src/MessageHandler/RemoveImageThumbnailsHandler.php'
    - 'tests/MessageHandler/PurgeCdn*'
    - 'tests/EventListener/ImageRemovalTest.php'
    - 'src/Command/CdnPurgeEventsCommand.php'
    - 'config/packages/cache.yaml'
    - 'docker/Caddyfile'
---

# Caching

- HTTP cache headers via the `Symfony\Component\HttpKernel\Attribute\Cache` attribute on controllers (e.g. `src/Controller/Location/EventController.php`): public pages use `#[Cache(maxage: 0, smaxage: …, public: true)]`, shared by Cloudflare, never kept by the browser (it would outlive a login). Reading the security token (`app.user`, `getUser()`, `is_granted()`) marks the session as used, which makes Symfony turn the response private; `SharedCacheListener` undoes that for visitors without a session or `REMEMBERME` cookie, so members always get private pages. Cloudflare only caches HTML through a cache rule that must bypass requests carrying either cookie. Never read the session (e.g. `app.flashes`) without checking `app.request.hasPreviousSession` first
- Event pages (`src/Cdn/EventPageCache.php`) stay in Cloudflare a day (a week once ended, never past the midnight an upcoming event ends) and carry `Cache-Tag: event,event-<id>,place-<id>,publisher-<id>`. `EventPageCachePurgeListener` purges an event's tag when a flush changes the event, its sessions, comments or participants, its place's address, or its publisher's name, logo, website or social links (one `PurgeCdnCacheTags` message of up to 100 tags per flush; `PurgeCdnCacheTagsHandler` packs consecutive messages into requests of 100 distinct tags); DQL bulk updates purge nothing. An imported event whose new picture is still to download is purged once, by the download's flush (`EventImageDownloadScheduler::defersPagePurge()`, `DownloadEventImages::$pageEventIds`), even when the picture does not change `bin/console app:cdn:purge-events` drops every event page in one API call (after a release that changes the event template)
- Built assets ship inside the Docker image (`public/build`, `public/bundles`). Production mounts the external volume `by-nightfr_assets` on `/app/public/build` of `app` and `app-images`; `deploy.sh` fills it from the new image right after the pull (see README), so every release's hashed files accumulate next to the current ones and old tabs or sent emails keep resolving; nothing prunes that volume. Caddy (`docker/Caddyfile`) serves `/build/*` and `/bundles/*` same-origin with one-year `immutable` headers, cached by Cloudflare. There is no separate asset host: `asset()` yields paths, so anything that needs an absolute URL (og:image, JSON-LD, emails) wraps it in `absolute_url()` / `UrlHelper`
- Redis for application caching (`$memoryCache` in `config/services.yaml`, bound to the `redis.app_cache_pool` pool)
- CDN purge (`src/Cdn/CloudflareCdnPurger.php`: files, tags or prefixes, 100 per call, throttled per Cloudflare quota: `cloudflare_purge` 5 tag/prefix requests a minute, `cloudflare_purge_files` 8 URL requests a second; the `PurgeCdnCache*` messages ride their own `cdn` transport and worker, since the Cloudflare throttle holds it up to 12 s per request) and thumbnail cleanup when an image is deleted or replaced, via the `PurgeCdnCacheUrl` (the original on the data host) / `RemoveImageThumbnails` messages dispatched by `src/EventListener/ImageListener.php`. `RemoveImageThumbnailsHandler` deletes the thumbnails from `thumbs.storage`, then queues a `PurgeCdnCachePrefix` for `by-night.fr/p/image/glide/vich/<path>/`, since Cloudflare keeps thumbnails a year. `tests/EventListener/ImageRemovalTest.php` runs the whole chain
