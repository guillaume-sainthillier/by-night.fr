<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Entity;

use App\Entity\PartnerOffer;
use App\Enum\AffiliateNetwork;
use App\Enum\Category;
use App\Enum\PartnerOfferCategory;
use App\Tests\AppKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * A partner's own sites, and the tracked link to one of their pages (the events booked through it, EventTicketOffers).
 */
final class PartnerOfferTest extends AppKernelTestCase
{
    public function testItsSitesAreKeptAsBareHostsWhateverIsTyped(): void
    {
        $offer = new PartnerOffer()->setHosts(['https://www.Nausicaa.fr/fr/billetterie', ' nausicaa.fr ', 'widget.thefork.com:443', '']);

        self::assertSame(['nausicaa.fr', 'widget.thefork.com'], $offer->getHosts());
    }

    public function testItSuitsTheCategoriesItNamesOrEveryOneWhenItNamesNone(): void
    {
        $offer = new PartnerOffer()->setEventCategories([Category::Food, Category::Concert, Category::Food]);

        self::assertSame([Category::Food, Category::Concert], $offer->getEventCategories());
        self::assertTrue($offer->suits(Category::Concert));
        self::assertFalse($offer->suits(Category::Workshop));
        self::assertTrue(new PartnerOffer()->suits(Category::Workshop));
    }

    public function testItOwnsItsSitesAndTheirSubdomainsOnly(): void
    {
        $offer = new PartnerOffer()->setHosts(['nausicaa.fr']);

        self::assertTrue($offer->owns('https://www.nausicaa.fr/fr'));
        self::assertTrue($offer->owns('https://billetterie.NAUSICAA.fr/'));
        self::assertFalse($offer->owns('https://notnausicaa.fr/'));
        self::assertFalse($offer->owns('https://nausicaa.fr.example.org/'));
        self::assertFalse($offer->owns('nausicaa.fr'));
    }

    /**
     * @return iterable<string, array{AffiliateNetwork, string, string}>
     */
    public static function provideDeeplinks(): iterable
    {
        yield 'Kwanko, its redirect replaced' => [
            AffiliateNetwork::Kwanko,
            'https://action.metaffiliation.com/trk.php?mclic=P513951589ED11B1&redir=https%3A%2F%2Fwww.nausicaa.fr%2Ffr',
            'https://action.metaffiliation.com/trk.php?mclic=P513951589ED11B1&redir=https%3A%2F%2Fwww.nausicaa.fr%2Ffr%2Fexpositions%3Fid%3D3',
        ];
        yield 'Kwanko, a text link without redirect' => [
            AffiliateNetwork::Kwanko,
            'https://action.metaffiliation.com/trk.php?mclic=P513951589ED11B1',
            'https://action.metaffiliation.com/trk.php?mclic=P513951589ED11B1&redir=https%3A%2F%2Fwww.nausicaa.fr%2Ffr%2Fexpositions%3Fid%3D3',
        ];
        yield 'Awin' => [
            AffiliateNetwork::Awin,
            'https://www.awin1.com/cread.php?awinmid=1234&awinaffid=5678',
            'https://www.awin1.com/cread.php?awinmid=1234&awinaffid=5678&ued=https%3A%2F%2Fwww.nausicaa.fr%2Ffr%2Fexpositions%3Fid%3D3',
        ];
        yield 'Impact' => [
            AffiliateNetwork::Impact,
            'https://partner.pxf.io/c/1/2/3?u=https%3A%2F%2Fwww.nausicaa.fr',
            'https://partner.pxf.io/c/1/2/3?u=https%3A%2F%2Fwww.nausicaa.fr%2Ffr%2Fexpositions%3Fid%3D3',
        ];
    }

    #[DataProvider('provideDeeplinks')]
    public function testItsTrackedLinkLeadsToThePageAsked(AffiliateNetwork $network, string $url, string $deeplink): void
    {
        $offer = new PartnerOffer()->setNetwork($network)->setUrl($url);

        self::assertSame($deeplink, $offer->getDeeplink('https://www.nausicaa.fr/fr/expositions?id=3'));
    }

    public function testItsSitesAloneAreReachEnough(): void
    {
        $offer = new PartnerOffer()
            ->setName('TheFork')
            ->setPitch('Réservez une table')
            ->setNetwork(AffiliateNetwork::Kwanko)
            ->setUrl('https://action.metaffiliation.com/trk.php?mclic=P1')
            ->setCategory(PartnerOfferCategory::Restaurant);
        $validator = self::getContainer()->get(ValidatorInterface::class);

        self::assertCount(1, $validator->validate($offer));
        self::assertCount(0, $validator->validate($offer->setHosts(['thefork.fr'])));
    }
}
