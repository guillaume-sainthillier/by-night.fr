<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;

/**
 * A passkey the login without password refuses (unknown, not verified on the device…): a 401, which passkeyLogin() of
 *
 * @silarhi/app-js shows as refused. Unlike web-auth's default, the answer does not tell why: the authenticator logs it
 */
final readonly class PasskeyLoginFailureHandler implements AuthenticationFailureHandlerInterface
{
    #[Override]
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return new JsonResponse(['status' => 'error'], Response::HTTP_UNAUTHORIZED);
    }
}
