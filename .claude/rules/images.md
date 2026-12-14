---
paths:
    - 'src/Picture/**'
    - 'tests/Picture/**'
    - 'config/packages/picasso.yaml'
    - 'src/Controller/Location/EventCardController.php'
    - 'src/Doctrine/EventListener/EventCardRemovalListener.php'
    - 'assets/og/**'
    - 'design/og/**'
---

# Images

- **Images**: Handled by the `silarhi/picasso-bundle` (`config/packages/picasso.yaml` — Glide transformer, blur placeholders, thumbnails cached in `thumbs.storage`). Render images with the `<twig:Picasso:Image>` component; per-entity picture services live in `src/Picture/` (e.g. `EventProfilePicture`, `UserProfilePicture`). An event page's og:image is its card (`App\Picture\EventCard`, served by `Location\EventCardController` next to the page, `/{location}/soiree/{slug}--{id}/og-image.jpg?v=<hash>`): poster, name, date, hours and venue drawn with Imagick on `assets/og/event.png`, the fixed layer `pnpm og-image` renders from `design/og/event.html` (with the site's default image, `assets/images/og-image.jpg`). A card (a ~60 KB JPEG) is drawn on first request into `og.storage` (private, the `og/` prefix of the bucket: `<id>/<hash>.jpg`) and streamed by that route; `?v=` changes with what it shows (that URL is cached a year, another version 302s to it), the former file is deleted when the next is drawn, and `EventCardRemovalListener` deletes an event's folder with it (not a DQL bulk delete)
