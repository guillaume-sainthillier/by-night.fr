<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Api\Processor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\FeedbackInput;
use App\Api\Model\FeedbackOutput;
use App\Entity\User;
use App\Manager\MailerManager;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * @implements ProcessorInterface<FeedbackInput, FeedbackOutput>
 */
final readonly class FeedbackProcessor implements ProcessorInterface
{
    public function __construct(
        private MailerManager $mailerManager,
        private Security $security,
        #[Autowire(service: 'limiter.feedback')]
        private RateLimiterFactoryInterface $limiterFactory,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): FeedbackOutput
    {
        /** @var User $user */
        $user = $this->security->getUser();

        // Each message is e-mailed to the moderators
        $limit = $this->limiterFactory->create((string) $user->getId())->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException($limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp(), 'Vous avez envoyé trop de messages, veuillez réessayer plus tard.');
        }

        $this->mailerManager->sendFeedbackEmail($user, $data->message);

        return new FeedbackOutput(message: "Merci pour votre retour\u{a0}!");
    }
}
