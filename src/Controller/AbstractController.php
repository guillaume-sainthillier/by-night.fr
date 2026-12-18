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
use App\Utils\PaginateTrait;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as BaseController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;

abstract class AbstractController extends BaseController
{
    use PaginateTrait;

    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    protected function getEntityManager(): EntityManagerInterface
    {
        return $this->entityManager;
    }

    /**
     * Renders what a widget's "Plus" button fetches (or the page the same URL shows outside
     * AJAX): search engines must not index it.
     *
     * @param array<string, mixed> $parameters
     */
    protected function renderFragment(string $view, array $parameters = []): Response
    {
        $response = $this->render($view, $parameters);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * The messages of a form's errors and of its fields', in one line.
     */
    protected function formErrors(FormInterface $form): string
    {
        $messages = [];
        foreach ($form->getErrors(true) as $error) {
            $messages[] = $error->getMessage();
        }

        return implode(' ', $messages);
    }

    public function getAppUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw new RuntimeException('Not an app user');
        }

        return $user;
    }
}
