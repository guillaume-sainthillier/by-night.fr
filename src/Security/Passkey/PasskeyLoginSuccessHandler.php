<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Security\Passkey;

use App\Security\TwoFactor\TwoFactorSuccessHandler;
use LogicException;
use Override;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * A login by passkey lands where a login with its second factor does (the page the member logged in from), as the
 * {"location": …} passkeyLogin() of @silarhi/app-js follows
 */
final readonly class PasskeyLoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private TwoFactorSuccessHandler $successHandler,
    ) {
    }

    #[Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $response = $this->successHandler->onAuthenticationSuccess($request, $token);
        if (!$response instanceof RedirectResponse) {
            throw new LogicException('The login by passkey must land on a redirection.');
        }

        return new JsonResponse(['location' => $response->getTargetUrl()]);
    }
}
