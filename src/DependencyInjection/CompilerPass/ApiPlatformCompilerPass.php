<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DependencyInjection\CompilerPass;

use ApiPlatform\Symfony\Bundle\DependencyInjection\Configuration as ApiPlatformConfiguration;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionPopulator;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class ApiPlatformCompilerPass implements CompilerPassInterface
{
    private const string HTTP_CACHE_FLUSHER = 'silverback.api_components.http_cache.flusher';
    private const string HTTP_CACHE_PURGER = 'silverback.api_components.http_cache.purger';
    private const string PUBLIC_CONTENT_PURGER = 'silverback.api_components.http_cache.public_content_purger';
    private const string BUFFERED_PURGER = 'api_platform.http_cache.purger.buffered';
    private const string INVALIDATION_CLIENT_PREFIX = 'api_platform.invalidation_http_client.';
    private const string GRAPHQL_ENABLED = 'api_platform.graphql.enabled';
    private const string EXCEPTION_TO_STATUS = 'api_platform.exception_to_status';
    private const string SERIALIZE_PAYLOAD_FIELDS = 'api_platform.validator.serialize_payload_fields';

    public function process(ContainerBuilder $container): void
    {
        $this->refuseGraphQl($container);

        $itemsPerPageParameterName = $container->getParameter('api_platform.collection.pagination.items_per_page_parameter_name');

        $container->findDefinition(CollectionPopulator::class)->setArgument('$itemsPerPageParameterName', $itemsPerPageParameterName);

        if ($container->hasAlias('api_platform.http_cache.purger')) {
            $container->removeDefinition('api_platform.doctrine.listener.http_cache.purge');
        } else {
            $container->removeDefinition(self::HTTP_CACHE_PURGER);
            $container->removeDefinition(self::PUBLIC_CONTENT_PURGER);
        }

        $this->bypassBufferedPurger($container);

        $this->configureHttpCacheFlusher($container);

        $this->appendApiPlatformDefaultExceptionStatuses($container);

        $this->serializeTwoFactorMethodsPayload($container);

        $apiPlatformMercurePublishListener = 'api_platform.doctrine.orm.listener.mercure.publish';
        if ($container->hasDefinition($apiPlatformMercurePublishListener)) {
            $container->removeDefinition($apiPlatformMercurePublishListener);
        }
    }

    private function refuseGraphQl(ContainerBuilder $container): void
    {
        if ($container->hasParameter(self::GRAPHQL_ENABLED) && $container->getParameter(self::GRAPHQL_ENABLED)) {
            throw new LogicException('The API Components Bundle does not support GraphQL: its access rules, publication, validation and write handling apply to HTTP operations only. Set "api_platform.graphql.enabled" to false (API Platform enables it by default when webonyx/graphql-php is installed).');
        }
    }

    private function appendApiPlatformDefaultExceptionStatuses(ContainerBuilder $container): void
    {
        /** @var ArrayNode $tree */
        $tree = (new ApiPlatformConfiguration())->getConfigTreeBuilder()->buildTree();
        $defaults = $tree->getChildren()['exception_to_status']->getDefaultValue();

        $container->setParameter(self::EXCEPTION_TO_STATUS, $container->getParameter(self::EXCEPTION_TO_STATUS) + $defaults);
    }

    private function bypassBufferedPurger(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::BUFFERED_PURGER)) {
            return;
        }

        $decoratedService = $container->getDefinition(self::BUFFERED_PURGER)->getDecoratedService();
        if (null === $decoratedService) {
            return;
        }

        $innerPurger = new Reference($decoratedService[1] ?? self::BUFFERED_PURGER . '.inner');

        if ($container->hasDefinition(self::HTTP_CACHE_PURGER)) {
            $container->getDefinition(self::HTTP_CACHE_PURGER)->replaceArgument(2, $innerPurger);
        }

        if ($container->hasDefinition(self::HTTP_CACHE_FLUSHER)) {
            $container->getDefinition(self::HTTP_CACHE_FLUSHER)->replaceArgument(0, $innerPurger);
        }
    }

    private function configureHttpCacheFlusher(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::HTTP_CACHE_FLUSHER)) {
            return;
        }

        $invalidationClients = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!str_starts_with($id, self::INVALIDATION_CLIENT_PREFIX)) {
                continue;
            }
            $invalidationClients[] = ['url' => $definition->getArgument(1), 'client' => new Reference($id)];
        }

        $container->getDefinition(self::HTTP_CACHE_FLUSHER)->setArgument('$invalidationClients', $invalidationClients);
    }

    private function serializeTwoFactorMethodsPayload(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(self::SERIALIZE_PAYLOAD_FIELDS)) {
            return;
        }
        $fields = $container->getParameter(self::SERIALIZE_PAYLOAD_FIELDS);
        if (!\is_array($fields) || \in_array(TwoFactorResponses::METHODS_PAYLOAD, $fields, true)) {
            return;
        }
        $container->setParameter(self::SERIALIZE_PAYLOAD_FIELDS, [...array_values($fields), TwoFactorResponses::METHODS_PAYLOAD]);
    }
}
