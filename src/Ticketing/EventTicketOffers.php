<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Ticketing;

use App\Entity\Event;
use App\Entity\PartnerOffer;
use App\Enum\EventStatus;
use App\Partner\PartnerOfferProvider;
use App\Utils\HtmlFormatter;
use App\Utils\PriceLabel;
use App\Utils\StartingPrice;

/**
 * Where to book an event, cheapest first: one offer per ticketing site among the event and the rows redirecting to it
 * (its duplicates), read as the page renders. Nothing is copied onto the event: each row keeps the price, status and
 * link of its own source, and its import keeps them up to date.
 *
 * The ticketing feeds are booked through our affiliate link (the row's source). A booking link, else a website, on a
 * partner's own site (PartnerOffer::$hosts: Nausicaá's exhibitions, from DATAtourisme, link to nausicaa.fr) is booked
 * through the partner's tracked link to that page, as an affiliate. The organizer's own booking earns us nothing: it is
 * only offered when no ticketing site sells the event.
 */
final readonly class EventTicketOffers
{
    public function __construct(
        private HtmlFormatter $htmlFormatter,
        private PartnerOfferProvider $partnerOfferProvider,
    ) {
    }

    /**
     * @return list<TicketOffer>
     */
    public function forEvent(Event $event): array
    {
        $rows = [$event];
        foreach ($event->getDuplicates() as $duplicate) {
            if (!$duplicate->isRemovedAtSource()) {
                $rows[] = $duplicate;
            }
        }

        /** @var array<string, TicketOffer> $bySeller */
        $bySeller = [];
        foreach ($rows as $row) {
            $offer = $this->offer($row);
            if (null === $offer) {
                continue;
            }

            // One offer per site: the one to buy, at its lowest price
            $key = $offer->affiliate ? $offer->seller : $offer->url;
            if (!isset($bySeller[$key]) || TicketOffer::compare($offer, $bySeller[$key]) < 0) {
                $bySeller[$key] = $offer;
            }
        }

        $offers = array_values($bySeller);
        $onSale = array_filter($offers, static fn (TicketOffer $offer): bool => $offer->affiliate && !$offer->soldOut);
        if ([] !== $onSale) {
            $offers = array_values(array_filter($offers, static fn (TicketOffer $offer): bool => $offer->affiliate));
        }

        usort($offers, TicketOffer::compare(...));

        return $offers;
    }

    private function offer(Event $row): ?TicketOffer
    {
        if (EventStatus::Cancelled === $row->getStatus()) {
            return null;
        }

        $partnerPage = null;
        if ($row->isAffiliate()) {
            $url = $row->getSource();
            $seller = $this->sellerOf((string) $row->getFromData());
        } else {
            $url = $this->htmlFormatter->ensureProtocol($row->getTicketUrl());
            $seller = null !== $url && '' !== $url ? $this->hostOf($url) : null;

            [$partner, $partnerPage] = $this->partnerOf($row, $url);
            if (null !== $partner) {
                $url = $partner->getDeeplink($partnerPage);
                $seller = (string) $partner->getName();
            }
        }

        if (null === $url || '' === $url || null === $seller) {
            return null;
        }

        return new TicketOffer(
            $seller,
            $url,
            $row->isAffiliate() || null !== $partnerPage,
            // Its own prices: a canonical's starting price is the lowest of its family (EventFamilyResolver)
            StartingPrice::fromPrices($row->getPrices()),
            PriceLabel::fromPrices($row->getPrices()),
            EventStatus::SoldOut === $row->getStatus(),
            $partnerPage,
        );
    }

    /**
     * The partner whose site the row's booking link is on, else one of its websites when it has no booking link (the
     * site of an aquarium sells its tickets), with that page.
     *
     * @return array{PartnerOffer, string}|array{null, null}
     */
    private function partnerOf(Event $row, ?string $ticketUrl): array
    {
        $candidates = null !== $ticketUrl && '' !== $ticketUrl ? [$ticketUrl] : array_map($this->htmlFormatter->ensureProtocol(...), $row->getWebsiteContacts() ?? []);
        foreach ($candidates as $page) {
            if (null === $page || '' === $page) {
                continue;
            }

            $partner = $this->partnerOfferProvider->getOwner($page);
            if (null !== $partner) {
                return [$partner, $page];
            }
        }

        return [null, null];
    }

    /**
     * The site, as its feed is named: "SeeTickets (ex Digitick)" is SeeTickets.
     */
    private function sellerOf(string $parserName): string
    {
        return mb_trim((string) preg_replace('/\s*\(.*\)$/', '', $parserName));
    }

    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? (string) preg_replace('/^www\./', '', $host) : null;
    }
}
