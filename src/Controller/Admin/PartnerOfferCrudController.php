<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\Admin;

use App\Admin\Field\VichImageField;
use App\Entity\PartnerOffer;
use App\Enum\AffiliateNetwork;
use App\Enum\Category;
use App\Enum\PartnerOfferCategory;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Field\UrlField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use Override;

/**
 * The affiliate programs that sell no dated event, shown on the pages of their cities, venues and events
 * (App\Partner\PartnerOfferProvider).
 */
#[AdminRoute(path: '/partner-offer', name: 'partner_offer')]
final class PartnerOfferCrudController extends AbstractCrudController
{
    public static function getEntityFqcn(): string
    {
        return PartnerOffer::class;
    }

    #[Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Offre partenaire')
            ->setEntityLabelInPlural('Offres partenaires')
            ->setSearchFields(['id', 'name', 'pitch', 'programId'])
            ->setDefaultSort(['priority' => 'DESC', 'name' => 'ASC']);
    }

    #[Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters->add(BooleanFilter::new('enabled'));
    }

    #[Override]
    public function configureFields(string $pageName): iterable
    {
        $id = IdField::new('id', 'ID');
        $offerPanel = FormField::addFieldset('Offre');
        $name = TextField::new('name', 'Nom');
        $pitch = TextField::new('pitch', 'Accroche')
            ->setHelp("Une ligne sous le nom : « Le plus grand aquarium d'Europe, à Boulogne-sur-Mer ».");
        $category = ChoiceField::new('category', 'Catégorie')
            ->setChoices($this->getChoices(PartnerOfferCategory::cases()))
            ->setFormTypeOption('choice_value', 'value');
        $image = VichImageField::new('imageFile', 'Photo')
            ->setHelp('En haut de la carte, recadrée en 16:10 : 1200 × 750 px conseillé. Sans photo, l\'icône de la catégorie.');

        $linkPanel = FormField::addFieldset('Lien affilié');
        $network = ChoiceField::new('network', 'Réseau')
            ->setChoices($this->getChoices(AffiliateNetwork::cases()))
            ->setFormTypeOption('choice_value', 'value');
        $programId = TextField::new('programId', 'Programme')
            ->setHelp("L'identifiant du programme chez le réseau (Kwanko « P80209 »), pour s'y retrouver.");
        $url = UrlField::new('url', 'Lien')
            ->setHelp('Le lien tracké ou le deeplink, tel que le réseau le donne (Kwanko : Supports › Lien texte ou Deeplink).');
        $hosts = ArrayField::new('hosts', 'Domaines du partenaire')
            ->setHelp("Facultatif : « nausicaa.fr ». Un événement dont la billetterie ou le site est sur l'un d'eux se réserve par le lien tracké, vers la même page (le paramètre de redirection du réseau), signalé « Lien affilié ».");

        $reachPanel = FormField::addFieldset('Où la montrer')
            ->setHelp("D'abord sur les pages des lieux qu'elle est, puis dans ses villes, dans les villes à moins du rayon de l'une d'elles, enfin dans tout le pays. Jamais sur un événement qui se réserve déjà chez elle.");
        $places = AssociationField::new('places', 'Lieux')
            ->setCrudController(PlaceCrudController::class)
            ->autocomplete()
            ->setHelp("Les lieux que l'offre est (Nausicaá pour Nausicaá) : elle passe en premier sur leur page et leurs événements.");
        $cities = AssociationField::new('cities', 'Villes')
            ->setCrudController(CityCrudController::class)
            ->autocomplete();
        $radius = IntegerField::new('radius', 'Rayon (km)')
            ->setHelp("Facultatif : la montrer aussi dans les villes à moins de ce rayon de l'une de ses villes.");
        $country = AssociationField::new('country', 'Pays')
            ->setCrudController(CountryCrudController::class)
            ->setHelp('Facultatif : la montrer dans toutes les villes du pays, après les offres de la ville.');
        $eventCategories = ChoiceField::new('eventCategories', "Catégories d'événements")
            ->setChoices($this->getChoices(Category::cases()))
            ->setFormTypeOption('choice_value', 'value')
            ->allowMultipleChoices()
            ->autocomplete()
            ->setHelp("Facultatif : les événements à qui elle va (TheFork : gastronomie, concerts, spectacles…). Sur leur page, elle passe juste après les offres du lieu ; elle quitte celle des événements d'une autre catégorie, jamais celle d'un événement encore sans catégorie. Les pages des villes et des lieux n'en tiennent pas compte.");

        $displayPanel = FormField::addFieldset('Affichage');
        $priority = IntegerField::new('priority', 'Priorité')
            ->setHelp("La plus haute d'abord, parmi les offres aussi proches de la page. 3 offres au plus par page.");
        $enabled = BooleanField::new('enabled', 'Active');
        $startDate = DateField::new('startDate', 'Du');
        $endDate = DateField::new('endDate', 'Au');

        $updatedAt = DateTimeField::new('updatedAt', 'Modifiée le');

        if (Crud::PAGE_INDEX === $pageName) {
            return [$id, $image, $name, $category, $network, $cities, $places, $country, $priority, $enabled, $updatedAt];
        }

        return [
            $offerPanel,
            $id->hideOnForm(),
            $name,
            $pitch,
            $category,
            $image,
            $linkPanel,
            $network,
            $programId,
            $url,
            $hosts,
            $reachPanel,
            $places,
            $cities,
            $radius,
            $country,
            $eventCategories,
            $displayPanel,
            $priority,
            $enabled,
            $startDate,
            $endDate,
            $updatedAt->hideOnForm(),
        ];
    }

    /**
     * @template T of AffiliateNetwork|Category|PartnerOfferCategory
     *
     * @param list<T> $cases
     *
     * @return array<string, T> the cases by their label
     */
    private function getChoices(array $cases): array
    {
        return array_combine(array_map(static fn (AffiliateNetwork|Category|PartnerOfferCategory $case): string => $case->getLabel(), $cases), $cases);
    }
}
