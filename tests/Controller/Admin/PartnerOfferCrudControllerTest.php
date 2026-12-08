<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\Admin;

use App\Enum\AffiliateNetwork;
use App\Enum\Category;
use App\Enum\PartnerOfferCategory;
use App\Factory\CityFactory;
use App\Factory\PartnerOfferFactory;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

final class PartnerOfferCrudControllerTest extends AppWebTestCase
{
    public function testTheIndexListsTheOffers(): void
    {
        $client = $this->createAdminClient();
        PartnerOfferFactory::createOne(['name' => 'Nausicaá', 'cities' => [CityFactory::createOne()]]);

        $client->request('GET', '/_administration/partner-offer');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Nausicaá');
    }

    public function testAnOfferIsCreatedForACity(): void
    {
        $client = $this->createAdminClient();
        $toulouse = CityFactory::toulouse()->create();

        $crawler = $client->request('GET', '/_administration/partner-offer/new');
        $form = $crawler->selectButton('Créer')->form([
            'PartnerOffer[name]' => 'Toulouse Croisières',
            'PartnerOffer[pitch]' => 'La Garonne et le canal du Midi en bateau',
            'PartnerOffer[url]' => 'https://action.metaffiliation.com/trk.php?mclic=P1',
            'PartnerOffer[priority]' => '5',
        ]);
        $this->select($form['PartnerOffer[category]'], PartnerOfferCategory::Cruise->value);
        $this->select($form['PartnerOffer[network]'], AffiliateNetwork::Kwanko->value);
        // An autocomplete field only lists what is selected: the city is posted as the search would add it
        $values = $form->getPhpValues();
        $values['PartnerOffer']['cities']['autocomplete'] = [(string) $toulouse->getId()];
        $client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects();
        $offer = PartnerOfferFactory::find(['name' => 'Toulouse Croisières']);
        self::assertSame(PartnerOfferCategory::Cruise, $offer->getCategory());
        self::assertSame(AffiliateNetwork::Kwanko, $offer->getNetwork());
        self::assertSame(5, $offer->getPriority());
        self::assertSame([$toulouse->getId()], $offer->getCities()->map(static fn ($city) => $city->getId())->getValues());
    }

    public function testAnOfferBookingThePartnersEventsNeedsOnlyItsSitesAndNamesTheEventsItSuits(): void
    {
        $client = $this->createAdminClient();

        $crawler = $client->request('GET', '/_administration/partner-offer/new');
        $form = $crawler->selectButton('Créer')->form([
            'PartnerOffer[name]' => 'TheFork',
            'PartnerOffer[pitch]' => 'Réservez une table',
            'PartnerOffer[url]' => 'https://action.metaffiliation.com/trk.php?mclic=P3',
        ]);
        $this->select($form['PartnerOffer[category]'], PartnerOfferCategory::Restaurant->value);
        $this->select($form['PartnerOffer[network]'], AffiliateNetwork::Kwanko->value);
        // The collection's rows are added by its JS: posted as it would add them
        $values = $form->getPhpValues();
        $values['PartnerOffer']['hosts'] = ['https://www.thefork.fr/', 'widget.thefork.com'];
        $values['PartnerOffer']['eventCategories'] = [Category::Food->value, Category::Theatre->value];
        $client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects();
        $offer = PartnerOfferFactory::find(['name' => 'TheFork']);
        self::assertSame(['thefork.fr', 'widget.thefork.com'], $offer->getHosts());
        self::assertSame([Category::Food, Category::Theatre], $offer->getEventCategories());
    }

    public function testAnOfferShownNowhereIsRefused(): void
    {
        $client = $this->createAdminClient();

        $crawler = $client->request('GET', '/_administration/partner-offer/new');
        $form = $crawler->selectButton('Créer')->form([
            'PartnerOffer[name]' => 'Nulle part',
            'PartnerOffer[pitch]' => 'Une offre sans ville',
            'PartnerOffer[url]' => 'https://action.metaffiliation.com/trk.php?mclic=P2',
        ]);
        $this->select($form['PartnerOffer[category]'], PartnerOfferCategory::Activity->value);
        $this->select($form['PartnerOffer[network]'], AffiliateNetwork::Awin->value);
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Choisissez au moins une ville, un lieu, un pays ou un domaine');
        self::assertSame(0, PartnerOfferFactory::count());
    }

    private function select(mixed $field, string $value): void
    {
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->select($value);
    }

    private function createAdminClient(): KernelBrowser
    {
        // createClient() first: factories boot the kernel and WebTestCase refuses a late client
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->admin()->create());

        return $client;
    }
}
