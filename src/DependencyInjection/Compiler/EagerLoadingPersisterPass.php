<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace App\DependencyInjection\Compiler;

use App\Elasticsearch\EagerLoadingObjectPersister;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Decorates the object persister of every index with {@see EagerLoadingObjectPersister}.
 */
final class EagerLoadingPersisterPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('fos_elastica.persister')) as $id) {
            $decoratorId = str_replace('fos_elastica.', 'app.eager_loading_', $id);
            $container->setDefinition($decoratorId, (new Definition(EagerLoadingObjectPersister::class))
                ->setDecoratedService($id)
                ->setArgument('$decorated', new Reference($decoratorId . '.inner'))
                // The index's model
                ->setArgument('$entityClass', $container->getDefinition($id)->getArgument(2))
                ->setAutowired(true));
        }
    }
}
