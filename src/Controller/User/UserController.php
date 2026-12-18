<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\User;

use App\Controller\AbstractController as BaseController;
use App\Entity\Event;
use App\Entity\User;
use App\Manager\UserRedirectManager;
use App\Repository\EventRepository;
use App\Repository\PublisherRepository;
use App\Stats\MemberProfileProvider;
use Pagerfanta\PagerfantaInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route(path: '/membres')]
final class UserController extends BaseController
{
    public const int EVENTS_PER_PAGE = 6;

    private const int TOP_CITIES = 3;

    #[Route(path: '/{slug<%patterns.slug%>}--{id<%patterns.id%>}', name: 'app_user_index', methods: ['GET'])]
    #[Route(path: '/{username<%patterns.slug%>}', name: 'app_user_index_old', methods: ['GET'])]
    public function index(UserRedirectManager $userRedirectManager, EventRepository $eventRepository, PublisherRepository $publisherRepository, MemberProfileProvider $memberProfileProvider, ?int $id = null, ?string $slug = null, ?string $username = null): Response
    {
        $user = $userRedirectManager->getUser($id, $slug, $username, 'app_user_index');

        $profile = $memberProfileProvider->get($user);

        return $this->render('user/index.html.twig', [
            'user' => $user,
            'publishers' => $publisherRepository->findByOwner($user),
            'nextEvents' => $this->paginateEvents($eventRepository, $user, true, 1),
            'previousEvents' => $this->paginateEvents($eventRepository, $user, false, 1),
            'favoriteEventsCount' => $profile->favoriteEvents,
            'publishedEventsCount' => $profile->stats->publishedEvents,
            'activity' => $profile->stats->activity,
            'distinctions' => $profile->distinctions,
            'cities' => \array_slice($profile->cities, 0, self::TOP_CITIES),
            'citiesCount' => \count($profile->cities),
            'cityEventsCount' => array_sum(array_column($profile->cities, 'events')),
            'places' => $profile->places,
            'placesCount' => $profile->placesCount,
            'categories' => \array_slice($profile->categories, 0, MemberProfileProvider::TOP_CATEGORIES),
            'categoriesCount' => \count($profile->categories),
            'categoryEventsCount' => array_sum(array_column($profile->categories, 'events')),
            'categoryThemes' => $profile->categoryThemes,
        ]);
    }

    #[Route(path: '/{slug<%patterns.slug%>}--{id<%patterns.id%>}/next/{page<%patterns.page%>}', name: 'app_user_events_next', defaults: ['upcoming' => true], methods: ['GET'])]
    #[Route(path: '/{slug<%patterns.slug%>}--{id<%patterns.id%>}/previous/{page<%patterns.page%>}', name: 'app_user_events_previous', defaults: ['upcoming' => false], methods: ['GET'])]
    public function eventsList(UserRedirectManager $userRedirectManager, EventRepository $eventRepository, bool $upcoming, int $page, ?int $id = null, ?string $slug = null): Response
    {
        $user = $userRedirectManager->getUser($id, $slug, null, $upcoming ? 'app_user_events_next' : 'app_user_events_previous');

        return $this->render('user/events_list.html.twig', [
            'events' => $this->paginateEvents($eventRepository, $user, $upcoming, $page),
            'user' => $user,
            'isNext' => $upcoming,
        ]);
    }

    /**
     * @return PagerfantaInterface<Event>
     */
    private function paginateEvents(EventRepository $eventRepository, User $user, bool $upcoming, int $page): PagerfantaInterface
    {
        return $this->createMultipleEagerLoadingPaginator(
            $eventRepository->findAllNextEvents($user, $upcoming),
            $eventRepository,
            $page,
            self::EVENTS_PER_PAGE,
            ['view' => 'events:user:list'],
        );
    }
}
