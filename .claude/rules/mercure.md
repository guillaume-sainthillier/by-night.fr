---
paths:
    - 'src/Mercure/**'
    - 'tests/Mercure/**'
    - 'config/packages/mercure.yaml'
    - 'assets/js/listeners/transfer-toasts.ts'
---

# Real-time (Mercure)

- **Real-time**: Mercure hub (protocol 1.0, own `mercure` container, `symfony/mercure-bundle`) on the site's origin under `/.well-known/mercure` (setup in the README). Members' updates are private, published with the resource's IRI as canonical topic and the member's channel as alternate (`App\Mercure\UserChannel::update()`); a page subscribes to the channel with `{{ user_channel_hub(app.user) }}` (the hub's URL; sets the subscriber cookie once per request, as the Twig `mercure()` bridge would, which throws when asked twice). Every personal-space page listens for its jobs and toasts when one is done (`assets/js/listeners/transfer-toasts.ts`)
