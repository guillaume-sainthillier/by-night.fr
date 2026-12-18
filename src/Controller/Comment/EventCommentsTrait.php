<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller\Comment;

use App\Entity\Comment;
use App\Entity\Event;
use App\Form\Type\CommentType;
use App\Repository\CommentRepository;
use Pagerfanta\PagerfantaInterface;
use Symfony\Component\Form\FormInterface;

/**
 * The comments of an event and their form, on its page (Location\EventController) and in their own requests
 * (CommentController). For a controller extending App\Controller\AbstractController.
 */
trait EventCommentsTrait
{
    /**
     * @return PagerfantaInterface<Comment>
     */
    private function paginateComments(CommentRepository $commentRepository, Event $event, int $page): PagerfantaInterface
    {
        return $this->createMultipleEagerLoadingPaginator(
            $commentRepository->findAllByEventQueryBuilder($event),
            $commentRepository,
            $page,
            CommentController::COMMENTS_PER_PAGE,
            // Kept on the event: no COUNT query
            nbResults: $event->getCommentCount(),
        );
    }

    private function createCommentForm(Event $event, Comment $comment): FormInterface
    {
        return $this->createForm(CommentType::class, $comment, [
            'action' => $this->generateUrl('app_comment_new', ['id' => $event->getId()]),
        ]);
    }
}
