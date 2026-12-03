<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\PersonalSpace;

use App\Analytics\AudienceQuery;
use App\Analytics\EventAudienceReport;
use App\App\PublisherContext;
use App\Controller\AbstractController as BaseController;
use App\Dto\EventDto;
use App\DtoFactory\EventDtoFactory;
use App\Entity\Event;
use App\Enum\EventBulkAction;
use App\Enum\EventListSort;
use App\Enum\PersonalEventFilter;
use App\Enum\SortOrder;
use App\Form\Type\AudienceQueryType;
use App\Form\Type\EventType;
use App\Manager\MemberEventBulkEditor;
use App\Manager\MemberEventPublisher;
use App\Repository\EventRepository;
use App\SearchRepository\DuplicateEventFinder;
use App\Security\Voter\EventVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A publisher's events, as the members who manage it see them in their personal space: its list, the bulk actions,
 * the new event form and each event's form. PublisherContextListener resolves {publisher} and checks they manage it.
 */
#[Route(path: '/organisateurs/{publisher<%patterns.slug%>}')]
final class EventController extends BaseController
{
    private const int EVENT_PER_PAGE = 50;

    public function __construct(
        EntityManagerInterface $entityManager,
        private readonly PublisherContext $publisherContext,
    ) {
        parent::__construct($entityManager);
    }

    #[Route(path: '/evenements', name: 'app_event_list', methods: ['GET'])]
    public function index(Request $request, EventRepository $eventRepository, EventAudienceReport $audienceReport): Response
    {
        $publisher = $this->publisherContext->get();
        $page = $request->query->getInt('page', 1);
        $q = $request->query->getString('q');
        // An unknown value (an old link, a hand-edited URL) lists every event rather than failing
        $filter = PersonalEventFilter::tryFrom($request->query->getString('status'));
        // The order of the URL (a column header clicked), else the one the publisher keeps, else the newest first
        $sort = EventListSort::tryFrom($request->query->getString('sort'));
        $order = null !== $sort
            ? (SortOrder::tryFrom($request->query->getString('direction')) ?? $sort->getFirstOrder())
            : $publisher->getEventListSortOrder();
        $sort ??= $publisher->getEventListSort() ?? EventListSort::DEFAULT;
        $order ??= $sort->getFirstOrder();
        $events = $this->createMultipleEagerLoadingPaginator(
            $eventRepository->findAllByPublisherQueryBuilder($publisher, $q ?: null, $filter, $sort, $order),
            $eventRepository,
            $page,
            self::EVENT_PER_PAGE,
            ['view' => 'events:personal-space:list'],
            fetchJoinCollection: false,
        );

        return $this->render('personal-space/index.html.twig', [
            'events' => $events,
            'q' => $q,
            'filter' => $filter,
            'publisher' => $publisher,
            'sort' => $sort,
            'order' => $order,
            'counts' => $eventRepository->countByPublisherAndFilter($publisher),
            'audience' => $audienceReport->lastDaysByEvent($events->getCurrentPageResults()),
        ]);
    }

    /**
     * Keeps the order the list is shown in as the publisher's (no sort: its own again, the newest first), then shows
     * the list in it, its search and status filter kept.
     */
    #[Route(path: '/evenements/ordre', name: 'app_event_list_order', methods: ['POST'])]
    public function saveOrder(Request $request): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('event-list-order', $payload->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $sort = EventListSort::tryFrom($payload->getString('sort'));
        $this->publisherContext->get()->setEventListOrder($sort, SortOrder::tryFrom($payload->getString('direction')));
        $this->getEntityManager()->flush();
        $this->addFlash('success', null === $sort
            ? 'Vos événements sont de nouveau listés du dernier créé au premier.'
            : 'Vos événements seront désormais listés dans cet ordre.');

        $status = PersonalEventFilter::tryFrom($payload->getString('status'));

        return $this->redirectToRoute('app_event_list', [
            'q' => $payload->getString('q') ?: null,
            'status' => $status?->value,
        ]);
    }

    /**
     * Publishes, hides or deletes the publisher's events picked in its list, or those of an import's report, then
     * goes back to that page ("_target_path", a path of the personal space).
     */
    #[Route(path: '/evenements/lot', name: 'app_event_bulk', methods: ['POST'])]
    public function bulk(Request $request, MemberEventBulkEditor $bulkEditor, TranslatorInterface $translator): Response
    {
        $payload = $request->getPayload();
        if (!$this->isCsrfTokenValid('event-bulk', $payload->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $target = $payload->getString('_target_path');
        // A local page of the personal space only: never another site
        $target = str_starts_with($target, '/espace-perso/') && !str_contains($target, '\\') ? $target : $this->generateUrl('app_event_list');

        $action = EventBulkAction::tryFrom($payload->getString('action'));
        $ids = array_map(intval(...), $payload->all('ids'));
        if (null === $action || [] === $ids) {
            $this->addFlash('warning', 'Choisissez au moins un événement, puis une action.');

            return $this->redirect($target);
        }

        $count = $bulkEditor->apply($this->publisherContext->get(), $ids, $action);
        $this->addFlash(0 === $count ? 'warning' : 'success', $translator->trans($action->getDoneMessage(), ['count' => $count], 'messages+intl-icu'));

        return $this->redirect($target);
    }

    #[Route(path: '/evenements/nouveau', name: 'app_event_new', methods: ['GET', 'POST'])]
    public function new(Request $request, MemberEventPublisher $memberEventPublisher): Response
    {
        if (!$this->isGranted(EventVoter::CREATE)) {
            return $this->redirectToRoute('app_event_list');
        }

        return $this->createEvent($request, $memberEventPublisher, $memberEventPublisher->createDto($this->getAppUser()));
    }

    /**
     * The new event form, filled in with a copy of one of the publisher's events ("Dupliquer"): an event alike, on
     * other dates mostly.
     */
    #[Route(path: '/evenements/create/{id<%patterns.id%>}', name: 'app_event_new_from', methods: ['GET', 'POST'])]
    #[IsGranted(EventVoter::SHOW, subject: 'event')]
    #[IsGranted(EventVoter::CREATE)]
    public function newFrom(Request $request, Event $event, MemberEventPublisher $memberEventPublisher): Response
    {
        $this->denyUnlessInContext($event);

        return $this->createEvent($request, $memberEventPublisher, $memberEventPublisher->createCopyDto($event, $this->getAppUser()), [
            'original' => $event,
        ]);
    }

    /**
     * The published events the member's new event likely repeats, asked by its form before it publishes it
     * (assets/js/utils/duplicates.ts).
     */
    #[Route(path: '/evenements/nouveau/doublons', name: 'app_event_new_duplicates', methods: ['POST'])]
    #[IsGranted(EventVoter::CREATE)]
    public function newDuplicates(Request $request, MemberEventPublisher $memberEventPublisher, DuplicateEventFinder $duplicateEventFinder): Response
    {
        return $this->renderDuplicates($request, $memberEventPublisher->createDto($this->getAppUser()), $duplicateEventFinder);
    }

    /**
     * The published events a draft likely repeats, before it goes online: from its form as filled in (POST), or as
     * saved, for the publish button of its preview (GET).
     */
    #[Route(path: '/evenements/{id<%patterns.id%>}/doublons', name: 'app_event_edit_duplicates', options: ['expose' => true], methods: ['GET', 'POST'])]
    #[IsGranted(EventVoter::EDIT, subject: 'event')]
    public function editDuplicates(Request $request, Event $event, EventDtoFactory $eventDtoFactory, DuplicateEventFinder $duplicateEventFinder): Response
    {
        $this->denyUnlessInContext($event);

        return $this->renderDuplicates($request, $eventDtoFactory->create($event), $duplicateEventFinder);
    }

    #[Route(path: '/evenements/{id<%patterns.id%>}', name: 'app_event_edit', methods: ['GET', 'POST'])]
    #[IsGranted(EventVoter::EDIT, subject: 'event')]
    public function edit(Request $request, Event $event, EventDtoFactory $eventDtoFactory, MemberEventPublisher $memberEventPublisher): Response
    {
        $this->denyUnlessInContext($event);
        $dto = $eventDtoFactory->create($event);
        $form = $this->createForm(EventType::class, $dto);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $event = $memberEventPublisher->update($dto, $this->isSavedAsDraft($form));
            $this->addFlash('success', $event->isDraft()
                ? "Votre brouillon a bien été enregistré\u{a0}: il n'est pas visible sur le site."
                : 'Votre événement a bien été modifié.');

            return $this->redirectToRoute('app_event_list');
        }

        return $this->render('personal-space/edit.html.twig', [
            'form' => $form,
            'event' => $event,
        ]);
    }

    /**
     * The visitors of the event's page and the clicks on its ticketing links, day by day (EventVisitSync).
     */
    #[Route(path: '/evenements/{id<%patterns.id%>}/statistiques', name: 'app_event_stats', methods: ['GET'])]
    #[IsGranted(EventVoter::EDIT, subject: 'event')]
    public function stats(Request $request, Event $event, EventAudienceReport $audienceReport): Response
    {
        $this->denyUnlessInContext($event);

        // A shortcut ("?period=") or dates picked ("?dateRange[from]="), the last 30 days without either
        $query = new AudienceQuery();
        $form = $this->createForm(AudienceQueryType::class, $query);
        $form->handleRequest($request);
        if ($form->isSubmitted() && !$form->isValid()) {
            $query = new AudienceQuery();
        }

        return $this->render('personal-space/stats.html.twig', [
            'event' => $event,
            'form' => $form,
            'query' => $query,
            'audience' => $audienceReport->forEvent($event, $query->getDateRange()),
        ]);
    }

    #[Route(path: '/evenements/{id<%patterns.id%>}', name: 'app_event_delete', methods: ['DELETE'])]
    #[IsGranted(EventVoter::DELETE, subject: 'event')]
    public function delete(Request $request, Event $event): Response
    {
        $this->denyUnlessInContext($event);

        // The delete forms carry a token only their page can issue: no other site can post them
        if (!$this->isCsrfTokenValid('delete-event-' . $event->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $em = $this->getEntityManager();
        $em->remove($event);
        $em->flush();
        $this->addFlash(
            'success',
            'Votre événement a bien été supprimé.'
        );

        return $this->redirectToRoute('app_event_list');
    }

    /**
     * An event is edited on the pages of its publisher: another one's URL does not reach it.
     */
    private function denyUnlessInContext(Event $event): void
    {
        if ($event->getPublisher()?->getId() !== $this->publisherContext->get()->getId()) {
            throw $this->createNotFoundException('The event is not one of this publisher.');
        }
    }

    /**
     * The list of the likely duplicates, shown in the confirmation dialog; nothing (204) when there is none. A posted
     * form is read as filled in, valid or not: its picture is left out by the page, its errors are the publication's
     * business.
     */
    private function renderDuplicates(Request $request, EventDto $dto, DuplicateEventFinder $duplicateEventFinder): Response
    {
        if ($request->isMethod('POST')) {
            $form = $this->createForm(EventType::class, $dto);
            $form->handleRequest($request);
            if (!$form->isSubmitted()) {
                throw new BadRequestHttpException('The event form was not sent.');
            }
        }

        $duplicates = $duplicateEventFinder->find($dto);
        if ([] === $duplicates) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        return $this->render('personal-space/_duplicates.html.twig', [
            'duplicates' => $duplicates,
        ]);
    }

    /**
     * The new event form, empty or filled in with a copy of an event: the event saved as the publisher's, then the list.
     *
     * @param array<string, mixed> $parameters
     */
    private function createEvent(Request $request, MemberEventPublisher $memberEventPublisher, EventDto $eventDto, array $parameters = []): Response
    {
        $form = $this->createForm(EventType::class, $eventDto);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // A picture chosen replaces the copied one, which is then not downloaded for nothing
            if (null !== $eventDto->imageFile) {
                $eventDto->imageUrl = null;
            }

            $event = $memberEventPublisher->create($eventDto, $this->publisherContext->get(), $this->isSavedAsDraft($form), $form->get('comment')->getData());
            $this->addFlash(
                'success',
                $event->isDraft()
                    ? "Votre brouillon a bien été enregistré\u{a0}: il n'est pas visible sur le site."
                    : "Votre événement a bien été créé. Merci\u{a0}!"
            );

            return $this->redirectToRoute('app_event_list');
        }

        return $this->render('personal-space/new.html.twig', ['form' => $form] + $parameters);
    }

    /**
     * Whether the event form was sent with its "Enregistrer en brouillon" button. Any other submission, the publish
     * button or Enter in a field (the browser then uses the form's first submit button, the publish one), publishes it.
     */
    private function isSavedAsDraft(FormInterface $form): bool
    {
        $saveDraft = $form->get('saveDraft');

        return $saveDraft instanceof ClickableInterface && $saveDraft->isClicked();
    }
}
