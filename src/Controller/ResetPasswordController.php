<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Controller;

use App\Entity\User;
use App\Form\ChangePasswordFormType;
use App\Form\ResetPasswordRequestFormType;
use App\Manager\MailerManager;
use App\Security\PasswordManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

#[Route(path: '/mot-de-passe-perdu')]
final class ResetPasswordController extends AbstractController
{
    use ResetPasswordControllerTrait;

    public function __construct(EntityManagerInterface $entityManager, private readonly ResetPasswordHelperInterface $resetPasswordHelper)
    {
        parent::__construct($entityManager);
    }

    /**
     * Display & process form to request a password reset.
     */
    #[Route(path: '', name: 'app_forgot_password_request', methods: ['GET', 'POST'])]
    public function request(Request $request, MailerManager $mailer, #[Autowire(service: 'limiter.password_reset_request')] RateLimiterFactoryInterface $limiterFactory): Response
    {
        $form = $this->createForm(ResetPasswordRequestFormType::class);
        $form->handleRequest($request);
        $throttled = false;
        if ($form->isSubmitted() && $form->isValid()) {
            // Each request e-mails a member: one address does not send them to many
            $throttled = !$limiterFactory->create((string) $request->getClientIp())->consume()->isAccepted();
            if (!$throttled) {
                return $this->processSendingPasswordResetEmail(
                    $form->get('email')->getData(),
                    $mailer
                );
            }

            $form->addError(new FormError('Vous avez demandé trop de liens en peu de temps\u{a0}: réessayez dans une heure.'));
        }

        return $this->render('reset-password/request.html.twig', [
            'requestForm' => $form,
            'tokenLifetime' => $this->resetPasswordHelper->getTokenLifetime(),
        ], new Response(status: $throttled ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_OK));
    }

    /**
     * Confirmation page after a user has requested a password reset.
     */
    #[Route(path: '/verifier-email', name: 'app_check_email', methods: ['GET', 'POST'])]
    public function checkEmail(): Response
    {
        // Generate a fake token if the user does not exist or someone hit this page directly.
        // This prevents exposing whether or not a user was found with the given email address or not
        if (null === ($resetToken = $this->getTokenObjectFromSession())) {
            $resetToken = $this->resetPasswordHelper->generateFakeResetToken();
        }

        return $this->render('reset-password/check-email.html.twig', [
            'resetToken' => $resetToken,
        ]);
    }

    /**
     * Validates and process the reset URL that the user clicked in their email.
     */
    #[Route(path: '/reset/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(Request $request, PasswordManager $passwordManager, ?string $token = null): Response
    {
        if ($token) {
            // We store the token in session and remove it from the URL, to avoid the URL being
            // loaded in a browser and potentially leaking the token to 3rd party JavaScript.
            $this->storeTokenInSession($token);

            return $this->redirectToRoute('app_reset_password');
        }

        $token = $this->getTokenFromSession();
        if (null === $token) {
            throw $this->createNotFoundException('No reset password token found in the URL or in the session.');
        }

        try {
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface $resetPasswordException) {
            $this->addFlash('error', new TranslatableMessage($resetPasswordException->getReason(), [], 'ResetPasswordBundle'));

            return $this->redirectToRoute('app_forgot_password_request');
        }

        // The token is valid; allow the user to change their password.
        $form = $this->createForm(ChangePasswordFormType::class);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // A password reset token should be used only once, remove it.
            $this->resetPasswordHelper->removeResetRequest($token);

            $passwordManager->change($user, $form->get('plainPassword')->getData());
            $this->getEntityManager()->flush();

            // The session is cleaned up after the password has been changed.
            $this->cleanSessionAfterReset();

            $this->addFlash('success', 'Votre mot de passe a bien été mis à jour.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('reset-password/reset.html.twig', [
            'resetForm' => $form,
        ]);
    }

    private function processSendingPasswordResetEmail(string $emailFormData, MailerManager $mailer): RedirectResponse
    {
        $user = $this->getEntityManager()->getRepository(User::class)->findOneBy([
            'email' => $emailFormData,
        ]);

        // Do not reveal whether a user account was found or not.
        if (null === $user) {
            return $this->redirectToRoute('app_check_email');
        }

        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
        } catch (ResetPasswordExceptionInterface $resetPasswordException) {
            $this->addFlash('error', new TranslatableMessage($resetPasswordException->getReason(), [], 'ResetPasswordBundle'));

            return $this->redirectToRoute('app_check_email');
        }

        $mailer->sendResetPasswordEmail($user, $resetToken);

        // Store the token object in session for retrieval in check-email route.
        $this->setTokenObjectInSession($resetToken);

        return $this->redirectToRoute('app_check_email');
    }
}
