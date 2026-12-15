<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\ApiResourceRouteFinder;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentPlacements;
use Silverback\ApiComponentsBundle\Helper\Publishable\PublishableStatusChecker;
use Silverback\ApiComponentsBundle\Mcp\ContentIriResolver;
use Silverback\ApiComponentsBundle\Mcp\HiddenContentChecker;
use Silverback\ApiComponentsBundle\Mcp\LiveChanges;
use Silverback\ApiComponentsBundle\Mcp\PublishableComponents;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\ToolRefusedException;
use Silverback\ApiComponentsBundle\Metadata\PageDataMetadata;
use Silverback\ApiComponentsBundle\Metadata\PageDataPropertyMetadata;
use Silverback\ApiComponentsBundle\Metadata\Provider\PageDataMetadataProvider;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentUsageRepository;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Silverback\ApiComponentsBundle\Tests\Helper\OrphanedResource\OrphanedResourceDatabaseTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

abstract class ContentToolsTestCase extends OrphanedResourceDatabaseTestCase
{
    protected bool $isGranted = true;
    protected bool $isLive = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry->method('getRepository')->willReturnCallback(fn (string $class): object => $this->entityManager->getRepository($class));
    }

    protected function iri(object|string $resource): string
    {
        return str_replace('\\', '.', \is_string($resource) ? '/' . $resource : parent::iri($resource));
    }

    protected function resourceFromIri(string $iri): object
    {
        return parent::resourceFromIri(str_replace('.', '\\', $iri));
    }

    protected function routeTo(Page|PageDataWithComponent $page, ?\DateTimeImmutable $liveAt): void
    {
        $route = (new Route())->setPath('/' . bin2hex(random_bytes(4)));
        $route->setName($route->getPath());
        $route->setLiveAt($liveAt);
        $page->setRoute($this->persist($route));
    }

    protected function publishableComponents(): PublishableComponents
    {
        $authorizationChecker = self::createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(fn (): bool => $this->isGranted);

        return new PublishableComponents(new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, 'true'));
    }

    protected function liveChanges(bool $isEnabled = true): LiveChanges
    {
        $authorizationChecker = self::createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(fn (): bool => $this->isGranted);
        $tokenStorage = new TokenStorage();
        $token = new AssistantToken(new InMemoryUser('admin', null), 'assistant', ['ROLE_CMS_ADMIN']);
        $token->setAttribute(AssistantToken::LIVE_CHANGES, $this->isLive);
        $tokenStorage->setToken($token);

        return new LiveChanges($tokenStorage, new PublishableStatusChecker($this->registry, $this->publishableAttributeReader, $authorizationChecker, 'true'), $isEnabled);
    }

    protected function hiddenContentChecker(): HiddenContentChecker
    {
        $metadata = new PageDataMetadata(PageDataWithComponent::class);
        $metadata->addProperty(new PageDataPropertyMetadata('component', DummyComponent::class, 'DummyComponent'));
        $metadataProvider = self::createStub(PageDataMetadataProvider::class);
        $metadataProvider->method('createAll')->willReturn([$metadata]);
        $pageDataProvider = new PageDataProvider(new RequestStack(), self::createStub(RouteRepository::class), $this->iriConverter, $metadataProvider, $this->registry, self::createStub(Security::class));

        return new HiddenContentChecker($this->registry, new ComponentPlacements($this->registry, $this->componentRelations, new ComponentUsageRepository($this->registry, $this->componentRelations), $pageDataProvider), $this->componentRelations, $this->publishableComponents());
    }

    protected function iriResolver(): ContentIriResolver
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('match')->willReturnCallback(static function (string $path): array {
            $parts = explode('/', substr($path, 1));
            $class = str_replace('.', '\\', $parts[0]);
            if (!class_exists($class)) {
                throw new ResourceNotFoundException();
            }

            return ['_api_resource_class' => $class, '_api_operation_name' => match (\count($parts)) {
                1 => 'get_collection',
                2 => 'get',
                default => 'usage',
            }];
        });
        $iriConverter = self::createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback($this->iri(...));
        $iriConverter->method('getResourceFromIri')->willReturnCallback($this->resourceFromIri(...));
        $names = self::createStub(ResourceNameCollectionFactoryInterface::class);
        $names->method('create')->willReturn(new ResourceNameCollection([Page::class, AbstractComponent::class, DummyPublishableComponent::class, DummyComponent::class, Collection::class]));
        $metadata = self::createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadata->method('create')->willReturnCallback(static fn (string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, [
            (new ApiResource(shortName: (new \ReflectionClass($class))->getShortName()))->withOperations(new Operations(['get' => new Get(name: 'get')])),
        ]));

        return new ContentIriResolver(new ApiResourceRouteFinder($router), $iriConverter, $names, $metadata);
    }

    protected static function assertRefused(int $status, string $message, \Closure $call): void
    {
        try {
            $call();
        } catch (ToolRefusedException $exception) {
            self::assertSame($status, $exception->status);
            self::assertStringContainsString($message, $exception->getMessage());

            return;
        }
        self::fail('The call was not refused.');
    }
}
