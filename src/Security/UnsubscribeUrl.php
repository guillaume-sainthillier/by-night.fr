<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security;

use App\Entity\User;
use App\Enum\EmailList;
use DateInterval;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The link of an e-mail that unsubscribes its member from its list without a login: signed with the app secret, so
 * that no one unsubscribes someone else by changing the id, and valid for a year, so that an old e-mail still works.
 * Its URL is also the List-Unsubscribe header the mailboxes post to in one click (RFC 8058).
 */
final readonly class UnsubscribeUrl
{
    public const string LIFETIME = 'P1Y';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private UriSigner $uriSigner,
    ) {
    }

    public function generate(User $user, EmailList $list): string
    {
        return $this->uriSigner->sign($this->urlGenerator->generate(
            $list->getRoute(),
            ['id' => $user->getId()],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ), new DateInterval(self::LIFETIME));
    }

    public function isValid(Request $request): bool
    {
        return $this->uriSigner->checkRequest($request);
    }
}
