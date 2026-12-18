<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\Doctrine\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps in onFlush the parents whose children are created, deleted, or changed in what decides whether and where they
 * are counted, the parent a child leaves included, then recounts them once flushed. The listener of each counter
 * registers onFlush and postFlush.
 *
 * @template TChild of object
 * @template TParent of object
 */
abstract class AbstractRecountListener implements ResetInterface
{
    /** @var array<int, TParent> */
    private array $parents = [];

    /**
     * @return class-string<TChild>
     */
    abstract protected function getChildClass(): string;

    /**
     * @return class-string<TParent>
     */
    abstract protected function getParentClass(): string;

    /**
     * The field of the child that holds its parent.
     */
    abstract protected function getParentField(): string;

    /**
     * What decides whether and where a child is counted, its parent field included.
     *
     * @return list<string>
     */
    abstract protected function getCountedFields(): array;

    /**
     * @param TChild $child
     */
    abstract protected function getParent(object $child): mixed;

    /**
     * Called after the flush, its parents forgotten.
     *
     * @param non-empty-array<int, TParent> $parents
     */
    abstract protected function recount(array $parents): void;

    /**
     * Whether this flush is watched at all.
     */
    protected function watches(): bool
    {
        return true;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if (!$this->watches()) {
            return;
        }

        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $childClass = $this->getChildClass();

        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof $childClass) {
                $this->add($this->getParent($entity));
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof $childClass) {
                continue;
            }

            $changeSet = $unitOfWork->getEntityChangeSet($entity);
            if ([] === array_intersect($this->getCountedFields(), array_keys($changeSet))) {
                continue;
            }

            // Moved to another parent: the one it leaves loses it
            if (isset($changeSet[$this->getParentField()])) {
                $this->add($changeSet[$this->getParentField()][0]);
            }

            $this->add($this->getParent($entity));
        }
    }

    public function postFlush(): void
    {
        $parents = $this->parents;
        $this->reset();

        if ([] !== $parents) {
            $this->recount($parents);
        }
    }

    public function reset(): void
    {
        $this->parents = [];
    }

    private function add(mixed $parent): void
    {
        $parentClass = $this->getParentClass();
        if ($parent instanceof $parentClass) {
            $this->parents[spl_object_id($parent)] = $parent;
        }
    }
}
