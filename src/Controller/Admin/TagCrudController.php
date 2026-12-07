<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\Admin;

use App\Entity\Tag;
use App\Enum\Category;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NullFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\NumericFilter;
use Override;
use Symfony\Component\Form\Extension\Core\Type\EnumType;

/**
 * The tags, the busiest first: each is mapped to the category of its events here ("Concerts" → Concert), or left a
 * theme ("En ville", "Brunch").
 */
#[AdminRoute(path: '/tag', name: 'tag')]
final class TagCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return Tag::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Tag')
            ->setEntityLabelInPlural('Tags')
            ->setDefaultSort(['upcomingEvents' => 'DESC', 'id' => 'ASC'])
            ->setSearchFields([
                'id',
                'name',
                'slug',
            ]);
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            // One filter a property: the tags still to map, and those mapped (sorted by category on the list)
            ->add(NullFilter::new('category', 'Catégorie')->setChoiceLabels('Sans catégorie', 'Avec une catégorie'))
            ->add(NumericFilter::new('upcomingEvents', 'Événements à venir'));
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        $id = IdField::new('id', 'ID');
        $name = TextField::new('name', 'Nom');
        $slug = TextField::new('slug');
        $category = ChoiceField::new('category', 'Catégorie')
            ->setChoices(array_combine(array_map(static fn (Category $category): string => $category->getName(), Category::cases()), Category::cases()))
            // The form posts the category's value ("theatre"), not its position in the list
            ->setFormType(EnumType::class)
            ->setFormTypeOptions(['class' => Category::class, 'choice_label' => static fn (Category $category): string => $category->getName()])
            ->setHelp('La catégorie des événements de ce tag ; laissée vide, le tag reste un thème.');
        $upcoming = IntegerField::new('upcomingEvents', 'À venir')
            ->setHelp('Événements à venir, en catégorie ou en thème, recomptés chaque nuit.');

        if (Crud::PAGE_INDEX === $pageName) {
            return [$id, $name, $category, $upcoming];
        }

        if (Crud::PAGE_DETAIL === $pageName) {
            return [$id, $name, $slug, $category, $upcoming];
        }

        return [
            $name,
            $slug,
            $category,
        ];
    }
}
