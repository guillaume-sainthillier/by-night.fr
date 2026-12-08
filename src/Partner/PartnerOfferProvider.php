<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Partner;

use App\Entity\City;
use App\Entity\Country;
use App\Entity\Event;
use App\Entity\PartnerOffer;
use App\Entity\Place;
use App\Enum\Category;
use App\Repository\PartnerOfferRepository;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The partner offers a page shows: those of its venue first, then those of its city, of the cities around within their
 * radius, and of its country; the higher priority first among the same rank. An event booked through a partner
 * (getOwner(), EventTicketOffers) leaves that partner out: its booking button already leads there.
 *
 * On an event's page, the offers meant for its category (PartnerOffer::$eventCategories) come right after its venue's,
 * wherever they are shown from (TheFork, country-wide, before the city's cruise on a concert), and those meant for
 * other categories are left out. An event of no category yet keeps them all, in the order of their places.
 *
 * The offers are a few dozen rows, loaded once per request and matched here rather than in SQL.
 */
final class PartnerOfferProvider implements ResetInterface
{
    public const int DEFAULT_LIMIT = 3;

    private const int RANK_PLACE = 0;

    private const int RANK_CITY = 1;

    private const int RANK_AROUND = 2;

    private const int RANK_COUNTRY = 3;

    private const float EARTH_RADIUS = 6371.0;

    /** @var list<PartnerOffer>|null */
    private ?array $shownOffers = null;

    public function __construct(
        private readonly PartnerOfferRepository $partnerOfferRepository,
        private readonly ClockInterface $clock,
    ) {
    }

    public function reset(): void
    {
        $this->shownOffers = null;
    }

    /**
     * @return list<PartnerOffer>
     */
    public function getForCity(City $city, int $limit = self::DEFAULT_LIMIT): array
    {
        return $this->match($city, $city->getCountry(), null, $limit);
    }

    /**
     * @return list<PartnerOffer>
     */
    public function getForPlace(Place $place, int $limit = self::DEFAULT_LIMIT): array
    {
        return $this->match($place->getCity(), $place->getCountry() ?? $place->getCity()?->getCountry(), $place, $limit);
    }

    /**
     * Those of its venue, but the partners it is booked through and those meant for other categories of events: an
     * event without a venue has no city to match either.
     *
     * @param list<string> $bookingUrls the links its booking buttons lead to, before the partners' tracking
     *
     * @return list<PartnerOffer>
     */
    public function getForEvent(Event $event, array $bookingUrls = [], int $limit = self::DEFAULT_LIMIT): array
    {
        $place = $event->getPlace();
        if (null === $place) {
            return [];
        }

        $excluded = array_values(array_filter(array_map($this->getOwner(...), $bookingUrls)));

        return $this->match($place->getCity(), $place->getCountry() ?? $place->getCity()?->getCountry(), $place, $limit, $excluded, $event->getCategory());
    }

    /**
     * The partner whose own site the link is on, if one shown today has it among its hosts; the higher priority first.
     */
    public function getOwner(string $url): ?PartnerOffer
    {
        $owners = array_filter($this->getShownOffers(), static fn (PartnerOffer $offer): bool => $offer->owns($url));
        usort($owners, static fn (PartnerOffer $a, PartnerOffer $b): int => [-$a->getPriority(), (string) $a->getName()] <=> [-$b->getPriority(), (string) $b->getName()]);

        return $owners[0] ?? null;
    }

    /**
     * @param list<PartnerOffer> $excluded
     * @param Category|null      $category the event's, on an event's page
     *
     * @return list<PartnerOffer>
     */
    private function match(?City $city, ?Country $country, ?Place $place, int $limit, array $excluded = [], ?Category $category = null): array
    {
        $ranked = [];
        foreach ($this->getShownOffers() as $offer) {
            if (\in_array($offer, $excluded, true) || (null !== $category && !$offer->suits($category))) {
                continue;
            }

            $rank = $this->getRank($offer, $city, $country, $place);
            if (null === $rank) {
                continue;
            }

            // The venue's own offers first, then those meant for the event's category, then the others by place
            $meant = null !== $category && [] !== $offer->getEventCategories();
            $ranked[] = ['offer' => $offer, 'key' => [self::RANK_PLACE === $rank ? 0 : 1, $meant ? 0 : 1, $rank, -$offer->getPriority(), (string) $offer->getName()]];
        }

        usort($ranked, static fn (array $a, array $b): int => $a['key'] <=> $b['key']);

        return \array_slice(array_column($ranked, 'offer'), 0, $limit);
    }

    /**
     * How closely the offer suits the page, the lower the closer; null when it does not suit it.
     */
    private function getRank(PartnerOffer $offer, ?City $city, ?Country $country, ?Place $place): ?int
    {
        if (null !== $place && array_any($offer->getPlaces()->toArray(), static fn (Place $offerPlace): bool => $offerPlace->getId() === $place->getId())) {
            return self::RANK_PLACE;
        }

        if (null !== $city) {
            if (array_any($offer->getCities()->toArray(), static fn (City $offerCity): bool => $offerCity->getId() === $city->getId())) {
                return self::RANK_CITY;
            }

            $radius = $offer->getRadius();
            if (null !== $radius && array_any($offer->getCities()->toArray(), static fn (City $offerCity): bool => self::getDistance($offerCity, $city) <= $radius)) {
                return self::RANK_AROUND;
            }
        }

        if (null !== $country && $offer->getCountry()?->getId() === $country->getId()) {
            return self::RANK_COUNTRY;
        }

        return null;
    }

    /**
     * @return list<PartnerOffer>
     */
    private function getShownOffers(): array
    {
        return $this->shownOffers ??= $this->partnerOfferRepository->findAllShownOn($this->clock->now());
    }

    /**
     * In km, as the crow flies.
     */
    private static function getDistance(City $from, City $to): float
    {
        $latitudeDelta = deg2rad((float) $to->getLatitude() - (float) $from->getLatitude());
        $longitudeDelta = deg2rad((float) $to->getLongitude() - (float) $from->getLongitude());
        $haversine = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad((float) $from->getLatitude())) * cos(deg2rad((float) $to->getLatitude())) * sin($longitudeDelta / 2) ** 2;

        return 2 * self::EARTH_RADIUS * asin(min(1.0, sqrt($haversine)));
    }
}
