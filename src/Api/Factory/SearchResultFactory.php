<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Api\Factory;

use App\Api\ApiResource\SearchResult;
use App\Entity\City;
use App\Entity\Event;
use App\Entity\Place;
use App\Entity\Tag;
use App\Entity\User;
use App\Utils\NextSessionLabel;
use MessageFormatter;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The results of the header search (SearchProvider) and of its suggestions (SearchSuggestionsProvider). Given the
 * highlights of a hit (Elastica's, by field), a result carries its label and short description with the words found
 * marked, each falling back on its plain value; without, it has none.
 */
final readonly class SearchResultFactory
{
    public function __construct(private UrlGeneratorInterface $urlGenerator)
    {
    }

    /**
     * @param array<string, list<string>>|null $highlights
     */
    public function event(Event $event, string $category, ?array $highlights = null): SearchResult
    {
        $placeName = $event->getPlace()?->getName() ?? '';

        return new SearchResult(
            id: 'event-' . $event->getId(),
            type: 'events',
            category: $category,
            label: (string) $event->getName(),
            shortDescription: $placeName,
            description: NextSessionLabel::of($event),
            url: $this->urlGenerator->generate('app_event_details', [
                'slug' => $event->getSlug(),
                'id' => $event->getId(),
                'location' => $event->getLocationSlug(),
            ]),
            highlightResult: $this->highlightResult($highlights, ['name', (string) $event->getName()], ['place.name', $placeName]),
        );
    }

    /**
     * A city found, with its country and population.
     *
     * @param array<string, list<string>>|null $highlights
     */
    public function city(City $city, ?array $highlights = null): SearchResult
    {
        $countryName = $city->getCountry()?->getName() ?? '';

        return $this->cityResult(
            $city,
            $countryName,
            null !== $city->getPopulation() ? $this->formatCount('{count, plural, one {# habitant} other {# habitants}}', $city->getPopulation()) : null,
            $this->highlightResult($highlights, ['name', $city->getName()], ['country.name', $countryName]),
        );
    }

    /**
     * A city suggested before a word is typed: its name only.
     */
    public function cityChip(City $city): SearchResult
    {
        return $this->cityResult($city, '', null, null);
    }

    /**
     * The venues, those without events to come too: their page says so.
     *
     * @param array<string, list<string>>|null $highlights
     */
    public function place(Place $place, ?array $highlights = null): SearchResult
    {
        $town = $place->getCityName() ?? $place->getCity()?->getName() ?? $place->getCountry()?->getName() ?? '';

        return new SearchResult(
            id: 'place-' . $place->getId(),
            type: 'places',
            category: 'Lieux',
            label: (string) $place->getName(),
            shortDescription: $town,
            description: $this->formatCount('{count, plural, =0 {Aucune sortie à venir} one {# sortie à venir} other {# sorties à venir}}', $place->getUpcomingEvents()),
            url: $this->urlGenerator->generate('app_agenda_by_place', [
                'location' => $place->getLocationSlug(),
                'placeSlug' => $place->getSlug(),
            ]),
            highlightResult: $this->highlightResult($highlights, ['name', (string) $place->getName()], ['cityName', $town]),
        );
    }

    /**
     * Only what the member's public profile shows: never their first or last name.
     *
     * @param array<string, list<string>>|null $highlights
     */
    public function user(User $user, ?array $highlights = null): SearchResult
    {
        $memberSince = $user->getCreatedAt()?->format('Y');

        return new SearchResult(
            id: 'user-' . $user->getId(),
            type: 'users',
            category: 'Membres',
            label: $user->getUsername(),
            shortDescription: null !== $memberSince ? 'Membre depuis ' . $memberSince : '',
            description: $this->formatCount('{count, plural, one {# événement} other {# événements}}', $user->getUserEvents()->count()),
            url: $this->urlGenerator->generate('app_user_index', ['slug' => $user->getSlug(), 'id' => $user->getId()]),
            highlightResult: $this->highlightResult($highlights, ['username', $user->getUsername()]),
        );
    }

    /**
     * @param string                           $location         the agenda the category leads to: a city's slug, or "france"
     * @param string                           $shortDescription what the chip says next to its name
     * @param array<string, list<string>>|null $highlights
     */
    public function tag(Tag $tag, string $location, string $shortDescription = '', ?array $highlights = null): SearchResult
    {
        return new SearchResult(
            id: 'tag-' . $tag->getId(),
            type: 'tags',
            category: 'Catégories',
            label: $tag->getName(),
            shortDescription: $shortDescription,
            description: null,
            url: $this->urlGenerator->generate('app_agenda_by_tag', [
                'location' => $location,
                'tagSlug' => $tag->getSlug(),
                'tagId' => $tag->getId(),
            ]),
            highlightResult: $this->highlightResult($highlights, ['name', $tag->getName()]),
        );
    }

    /**
     * @param array<string, array<string, string>>|null $highlightResult
     */
    private function cityResult(City $city, string $shortDescription, ?string $description, ?array $highlightResult): SearchResult
    {
        return new SearchResult(
            id: 'city-' . $city->getId(),
            type: 'cities',
            category: 'Villes',
            label: $city->getName(),
            shortDescription: $shortDescription,
            description: $description,
            url: $this->urlGenerator->generate('app_location_index', ['location' => $city->getSlug()]),
            highlightResult: $highlightResult,
        );
    }

    /**
     * @param array<string, list<string>>|null $highlights
     * @param array{string, string}            $label            the field highlighted and the plain label
     * @param array{string, string}|null       $shortDescription the field highlighted and the plain short description
     *
     * @return array<string, array{value: string}>|null
     */
    private function highlightResult(?array $highlights, array $label, ?array $shortDescription = null): ?array
    {
        if (null === $highlights) {
            return null;
        }

        $result = ['label' => ['value' => $highlights[$label[0]][0] ?? $label[1]]];
        if (null !== $shortDescription) {
            $result['shortDescription'] = ['value' => $highlights[$shortDescription[0]][0] ?? $shortDescription[1]];
        }

        return $result;
    }

    /**
     * Agrees the noun with the count and groups thousands the French way ("1 habitant", "12 345 habitants").
     */
    private function formatCount(string $pattern, int $count): string
    {
        return MessageFormatter::formatMessage('fr', $pattern, ['count' => $count])
            ?: throw new RuntimeException(intl_get_error_message());
    }
}
