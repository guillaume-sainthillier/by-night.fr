<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller;

use App\Enum\EmailList;
use App\Repository\UserRepository;
use App\Security\UnsubscribeUrl;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The unsubscribe link of an e-mail (App\Enum\EmailList). No login: the signature of the link proves who it is for.
 * Opening it only asks (the mail scanners open every link); the page's button posts to it, and so does the mailbox's
 * own button (RFC 8058, "List-Unsubscribe=One-Click"), which reads nothing back.
 */
final class UnsubscribeController extends AbstractController
{
    #[Route(path: '/newsletter/desinscription/{id<%patterns.id%>}', name: 'app_weekend_digest_unsubscribe', defaults: ['list' => EmailList::WeekendDigest->value], methods: ['GET', 'POST'])]
    #[Route(path: '/abonnements/desinscription/{id<%patterns.id%>}', name: 'app_follow_alerts_unsubscribe', defaults: ['list' => EmailList::FollowAlerts->value], methods: ['GET', 'POST'])]
    #[Route(path: '/alertes-sorties/{id<%patterns.id%>}/desabonnement', name: 'app_outing_alerts_unsubscribe', defaults: ['list' => EmailList::OutingAlerts->value], methods: ['GET', 'POST'])]
    #[Route(path: '/nouveautes-organisateurs/desinscription/{id<%patterns.id%>}', name: 'app_publisher_news_unsubscribe', defaults: ['list' => EmailList::PublisherNews->value], methods: ['GET', 'POST'])]
    public function unsubscribe(Request $request, EmailList $list, int $id, UnsubscribeUrl $unsubscribeUrl, UserRepository $userRepository): Response
    {
        $user = $userRepository->find($id);
        if (null === $user || !$unsubscribeUrl->isValid($request)) {
            throw $this->createNotFoundException('This link is not one of our e-mails.');
        }

        $unsubscribed = false;
        if ($request->isMethod('POST')) {
            if ($list->isSubscribed($user)) {
                $list->unsubscribe($user);
                $this->getEntityManager()->flush();
                $unsubscribed = true;
            }

            if ('One-Click' === $request->request->getString('List-Unsubscribe')) {
                return new Response('', Response::HTTP_OK, ['X-Robots-Tag' => 'noindex']);
            }
        }

        $response = $this->render('unsubscribe.html.twig', [
            'list' => $list,
            'subscribed' => $list->isSubscribed($user),
            'unsubscribed' => $unsubscribed,
        ]);
        // Only ever linked from an e-mail
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
