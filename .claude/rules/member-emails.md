---
paths:
    - 'src/Outing/**'
    - 'tests/Outing/**'
    - 'src/Follow/**'
    - 'tests/Follow/**'
    - 'src/Digest/**'
    - 'tests/Digest/**'
    - 'src/Entity/UserEvent.php'
    - 'src/Entity/Follow.php'
    - 'src/Enum/EmailList.php'
    - 'src/Security/UnsubscribeUrl.php'
    - 'src/Controller/UnsubscribeController.php'
    - 'tests/Controller/UnsubscribeControllerTest.php'
    - 'src/Controller/PersonalSpace/FollowController.php'
    - 'src/Doctrine/EventListener/OutingChangeListener.php'
    - 'src/Command/OutingAlertsSendCommand.php'
    - 'src/Command/FollowAlertsSendCommand.php'
    - 'src/Command/DigestSendCommand.php'
    - 'assets/js/listeners/follow.ts'
    - 'templates/components/FollowButton.html.twig'
    - 'templates/personal-space/follows.html.twig'
    - 'templates/unsubscribe.html.twig'
    - 'templates/email/outing-changed.*'
    - 'templates/email/follow-alert.*'
    - 'templates/email/weekend-digest.*'
---

# Members' e-mails: outing alerts, follows, weekend selection, unsubscribe links

## Outing Alerts

The members going to an event or keeping it as a favourite (`UserEvent`) are e-mailed when its dates, venue or status change (`App\Outing`). `OutingChangeListener` only flags the event (`Event::$flaggedForAlertAt`, moved to each change's time, written by the same UPDATE; hiding it or publishing it again flags it too); `app:outing-alerts:send` (host cron, four times a day, see the README) runs `OutingChangeNotifier::sendFlagged()`: the events flagged before the run started (strictly: the flag keeps whole seconds), 500 at a time, are compared to what each follower knows (`UserEvent::$knownState`, `OutingChanges`), then unflagged, unless a change came meanwhile, a follower already heard of the event today (one alert a day: told by the next day's first run) or an e-mail could not leave (tried again by the next run). An address the mailer refuses (a legacy "First Last@domain") is skipped and listed by the command, its follower knowing the event as it is, as when the alerts are off. Each alert records `knownState` and `alertedAt` as soon as it left, so a run again sends nothing twice; a lock keeps two runs apart. A DQL bulk update flags nothing

## Unsubscribe links

Each list of e-mails a member gets until they ask to stop is a case of `App\Enum\EmailList` (weekend selection, follow alerts, outing alerts, publishers' news: its wording, its switch on `User`, its UTM source); `EmailList::canSendTo()` says whether a member gets it (enabled, subscribed, an address that reaches them). Its e-mails, sent through `MailerManager::sendListEmail()`, carry `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) to a link `App\Security\UnsubscribeUrl` signs for a year, which needs no login; `App\Controller\UnsubscribeController` answers all four (each list keeps the path of its links already sent): a GET only asks (mail scanners open every link), a POST unsubscribes, and the mailbox's one-click POST gets an empty 200

## Follows

A member follows a publisher or a venue (`App\Entity\Follow`, one of the two set; the "Suivre" button `<twig:FollowButton>` on their pages, `assets/js/listeners/follow.ts`, `PUT /api/publishers/{id}/follow` / `/api/places/{id}/follow` with `{following}`; a visitor logs in first and comes back with `#suivre`) and hears by e-mail of its new events (`App\Follow`). An event is new from `Event::$publishedAt`, stamped by `stampPublication()` (on persist and update) when it is first saved online, kept when put back to a draft and online again; the events online before were given their creation (`Version20261126092535`), so an empty one is never online. `app:follows:send-alerts` (host cron, daily, see the README) queues one `SendFollowAlert` per member following someone, not told today, with `User::$followAlerts` and a deliverable address; `FollowAlertSender` lists the events online since `User::$followAlertsSentAt` and after the member followed their publisher or venue, still to come, not drafts nor duplicates (`EventRepository::findPublishedForFollowers()`, one query per kind), 12 at most and the others counted, then moves `followAlertsSentAt` to the run's time, e-mail or not. The e-mail carries `List-Unsubscribe` to a signed URL (`UnsubscribeUrl`, `EmailList::FollowAlerts`) that turns the alerts off and keeps the follows. "Mes abonnements" (`/espace-perso/abonnements`) lists them

## Weekend Selection

The members who ask for it on their profile (`User::$weekendDigest`, with their city) get each Thursday the weekend's best events of their city (`App\Digest`). `app:digest:send` (host cron, Thursday 6:30 UTC, see the README) runs `WeekendDigestScheduler`: one `SendWeekendDigest` message per member not yet sent the week's (`async` transport). `WeekendDigestSender` sends it once a week at most (`User::$weekendDigestSentWeek`, the ISO week) and not when the city has fewer than 3 events; `WeekendDigestSelector` takes what the city's agenda lists for the weekend (Elasticsearch, 500 at most), then the events with a picture and the most followed first, leaving out drafts, duplicates and the events cancelled, postponed, rescheduled or moved online (`EventRepository::findMostFollowedAmong()`). The e-mail carries `List-Unsubscribe` + `List-Unsubscribe-Post` (RFC 8058) to a signed URL that needs no login (`UnsubscribeUrl`, `EmailList::WeekendDigest`). This e-mail and the outing alerts skip the addresses that would not reach the member (made up for a former Twitter or Facebook login, or not logged in since 2018): `User::hasDeliverableEmail()`, the same check in the recipients' query (`UserRepository::andWhereDeliverableEmail()`)
