<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\Admin;

use App\Entity\Category;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Override;

/**
 * The categories of the events (Category): their names, their order, the menu's shortcuts, the schema.org type of
 * their events and the words that recognize them. The tags are mapped to them from the tags' page.
 */
#[AdminRoute(path: '/category', name: 'category')]
final class CategoryCrudController extends AbstractCrudController
{
    /** The schema.org Event types Google reads, by label */
    private const array SCHEMA_TYPES = [
        'Concert, musique (MusicEvent)' => 'MusicEvent',
        'Théâtre, spectacle (TheaterEvent)' => 'TheaterEvent',
        'Humour (ComedyEvent)' => 'ComedyEvent',
        'Danse (DanceEvent)' => 'DanceEvent',
        'Exposition (ExhibitionEvent)' => 'ExhibitionEvent',
        'Projection (ScreeningEvent)' => 'ScreeningEvent',
        'Festival (Festival)' => 'Festival',
        'Jeune public (ChildrensEvent)' => 'ChildrensEvent',
        'Conférence, atelier (EducationEvent)' => 'EducationEvent',
        'Littérature (LiteraryEvent)' => 'LiteraryEvent',
        'Sport (SportsEvent)' => 'SportsEvent',
        'Vente, marché (SaleEvent)' => 'SaleEvent',
        'Gastronomie (FoodEvent)' => 'FoodEvent',
        'Soirée (SocialEvent)' => 'SocialEvent',
        'Salon professionnel (BusinessEvent)' => 'BusinessEvent',
    ];

    public static function getEntityFqcn(): string
    {
        return Category::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Catégorie')
            ->setEntityLabelInPlural('Catégories')
            ->setDefaultSort(['position' => 'ASC', 'name' => 'ASC'])
            ->setSearchFields(['name', 'pluralName', 'slug']);
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        $id = IdField::new('id', 'ID');
        $name = TextField::new('name', 'Nom')->setHelp('Le nom d’un événement de la catégorie : « Concert ».');
        $pluralName = TextField::new('pluralName', 'Nom de la page')->setHelp('« Concerts », « Sorties en famille ».');
        $slug = TextField::new('slug', 'Adresse')
            ->setHelp('/toulouse/agenda/sortir/<adresse> : gardée quand le nom change, laissée vide elle suit le nom.');
        $position = IntegerField::new('position', 'Ordre');
        $inMenu = BooleanField::new('inMenu', 'Dans le menu');
        $icon = TextField::new('icon', 'Icône')->setHelp('Un nom UX Icons : « lucide:music ».');
        $schemaType = ChoiceField::new('schemaType', 'Type schema.org')
            ->setChoices(self::SCHEMA_TYPES)
            ->setHelp('Le type de ses événements pour Google ; vide, « Event ».');
        $keywords = ArrayField::new('keywords', 'Mots-clés')
            ->setHelp('Les mots qui la reconnaissent dans le nom ou la description d’un événement sans catégorie de sa source.');
        $tags = AssociationField::new('tags', 'Tags');

        if (Crud::PAGE_INDEX === $pageName) {
            return [$position, $name, $pluralName, $slug, $inMenu, $tags];
        }

        if (Crud::PAGE_DETAIL === $pageName) {
            return [$id, $name, $pluralName, $slug, $position, $inMenu, $icon, $schemaType, $keywords, $tags];
        }

        return [$name, $pluralName, $slug, $position, $inMenu, $icon, $schemaType, $keywords];
    }
}
