<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Enum;

use App\Entity\User;

/**
 * The e-mails a member gets until they ask to stop, each with its unsubscribe link (App\Security\UnsubscribeUrl,
 * App\Controller\UnsubscribeController) and its switch on the profile.
 */
enum EmailList: string
{
    /** The weekend's best events of the member's city, each Thursday (App\Digest) */
    case WeekendDigest = 'weekend-digest';

    /** The new events of the publishers and venues the member follows (App\Follow) */
    case FollowAlerts = 'follow-alerts';

    /** The changes of the events the member goes to or keeps (App\Outing) */
    case OutingAlerts = 'outing-alerts';

    /** What changed on the site, to the publishers' owners (App\Newsletter) */
    case PublisherNews = 'publisher-news';

    /**
     * The route of its unsubscribe link: each list keeps the path of its links already sent.
     */
    public function getRoute(): string
    {
        return match ($this) {
            self::WeekendDigest => 'app_weekend_digest_unsubscribe',
            self::FollowAlerts => 'app_follow_alerts_unsubscribe',
            self::OutingAlerts => 'app_outing_alerts_unsubscribe',
            self::PublisherNews => 'app_publisher_news_unsubscribe',
        };
    }

    public function getTitle(): string
    {
        return match ($this) {
            self::WeekendDigest => 'Sélection du week-end',
            self::FollowAlerts => 'Nouveaux événements de mes abonnements',
            self::OutingAlerts => 'Alertes de mes sorties',
            self::PublisherNews => 'Nouveautés pour les organisateurs',
        };
    }

    /**
     * What the unsubscribe page asks, before the member confirms.
     */
    public function getQuestion(): string
    {
        return match ($this) {
            self::WeekendDigest => "Ne plus recevoir la sélection du week-end\u{a0}?",
            self::FollowAlerts => "Ne plus recevoir les nouveaux événements que vous suivez\u{a0}?",
            self::OutingAlerts => "Ne plus être prévenu des changements de vos sorties\u{a0}?",
            self::PublisherNews => "Ne plus recevoir nos nouveautés\u{a0}?",
        };
    }

    /**
     * What these e-mails are, under the question.
     */
    public function getDescription(): string
    {
        return match ($this) {
            self::WeekendDigest => 'Chaque jeudi, vous recevez par e-mail les meilleures sorties du week-end dans votre ville.',
            self::FollowAlerts => "Quand un organisateur ou un lieu que vous suivez annonce un événement, nous vous l'écrivons, une fois par jour au plus. Vous continuerez de les suivre.",
            self::OutingAlerts => "Quand un événement où vous avez dit «\u{a0}J'y vais\u{a0}!\u{a0}» est annulé, change de dates ou de lieu, nous vous l'écrivons.",
            self::PublisherNews => "Une fois par mois au plus, By Night écrit aux organisateurs ce qui change pour leurs événements. Les autres e-mails (vos liens de connexion, vos rappels) continueront d'arriver.",
        };
    }

    /**
     * The source of the UTM parameters of its e-mails' links (App\Utils\Utm::email()).
     */
    public function getUtmSource(): string
    {
        return match ($this) {
            self::WeekendDigest => 'weekend-digest',
            self::FollowAlerts => 'follow-alert',
            self::OutingAlerts => 'outing-alert',
            self::PublisherNews => 'publisher-news',
        };
    }

    /**
     * Whether the member gets these e-mails: their account is enabled, they did not turn them off, and their address
     * would reach them (User::hasDeliverableEmail()).
     */
    public function canSendTo(User $user): bool
    {
        return $user->isEnabled() && $this->isSubscribed($user) && $user->hasDeliverableEmail();
    }

    public function isSubscribed(User $user): bool
    {
        return match ($this) {
            self::WeekendDigest => $user->isWeekendDigest(),
            self::FollowAlerts => $user->isFollowAlerts(),
            self::OutingAlerts => $user->isOutingAlerts(),
            self::PublisherNews => $user->isPublisherNews(),
        };
    }

    public function unsubscribe(User $user): void
    {
        match ($this) {
            self::WeekendDigest => $user->setWeekendDigest(false),
            self::FollowAlerts => $user->setFollowAlerts(false),
            self::OutingAlerts => $user->setOutingAlerts(false),
            self::PublisherNews => $user->setPublisherNews(false),
        };
    }
}
