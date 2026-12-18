<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\App;

use App\Entity\Event;
use App\Entity\EventExport;
use App\Entity\EventImport;
use App\Entity\Publisher;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The publisher whose organizer pages the member is on (/espace-perso/organisateurs/{publisher}/…), resolved from the
 * URL by PublisherContextListener. Never from the session: two tabs on two publishers stay apart.
 */
final class PublisherContext implements ResetInterface
{
    private ?Publisher $publisher = null;

    public function set(Publisher $publisher): void
    {
        $this->publisher = $publisher;
    }

    public function find(): ?Publisher
    {
        return $this->publisher;
    }

    public function get(): Publisher
    {
        return $this->publisher ?? throw new LogicException('This page is not one of a publisher.');
    }

    /**
     * An event or a job is reached on the pages of its publisher only: another one's URL does not lead to it.
     *
     * @throws NotFoundHttpException
     */
    public function denyUnlessOwns(Event|EventImport|EventExport $subject): void
    {
        if ($subject->getPublisher()?->getId() !== $this->get()->getId()) {
            throw new NotFoundHttpException(\sprintf('This %s is not one of this publisher.', $subject instanceof Event ? 'event' : 'job'));
        }
    }

    public function reset(): void
    {
        $this->publisher = null;
    }
}
