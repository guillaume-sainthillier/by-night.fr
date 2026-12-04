<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Tests\Controller\Admin;

use App\Factory\CategoryFactory;
use App\Factory\TagFactory;
use App\Factory\UserFactory;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function Zenstruck\Foundry\Persistence\save;

final class CategoryCrudControllerTest extends AppWebTestCase
{
    public function testTheIndexListsTheCategoriesInTheirOrderWithTheirTags(): void
    {
        $client = $this->createAdminClient();
        $concert = CategoryFactory::createOne(['name' => 'Concert', 'pluralName' => 'Concerts', 'position' => 10, 'inMenu' => true]);
        CategoryFactory::createOne(['name' => 'Théâtre', 'pluralName' => 'Théâtre', 'position' => 20]);
        TagFactory::createOne(['name' => 'Jazz', 'category' => $concert]);
        TagFactory::createOne(['name' => 'Rock', 'category' => $concert]);

        $crawler = $client->request('GET', '/_administration/category');

        self::assertResponseIsSuccessful();
        self::assertSame(['Concert', 'Théâtre'], $crawler->filter('td[data-column="name"]')->each(static fn ($cell): string => trim($cell->text())));
        self::assertStringContainsString('2', $crawler->filter('td[data-column="tags"]')->first()->text());
    }

    /**
     * Its slug names its pages (/toulouse/agenda/sortir/concert): made from the name once, then kept.
     */
    public function testANewCategoryTakesItsSlugFromItsNameAndKeepsIt(): void
    {
        $client = $this->createAdminClient();

        $client->request('GET', '/_administration/category/new');
        $client->submitForm('Créer', [
            'Category[name]' => 'Musique classique',
            'Category[pluralName]' => 'Musique classique',
            'Category[slug]' => '',
        ]);

        self::assertResponseRedirects();
        $category = CategoryFactory::find(['name' => 'Musique classique']);
        self::assertSame('musique-classique', $category->getSlug());

        $category->setName('Classique');
        save($category);
        self::assertSame('musique-classique', CategoryFactory::find(['name' => 'Classique'])->getSlug());
    }

    private function createAdminClient(): KernelBrowser
    {
        // createClient() first: factories boot the kernel and WebTestCase refuses a late client
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->admin()->create());

        return $client;
    }
}
