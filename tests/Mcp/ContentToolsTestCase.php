<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mcp;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\RoutePrefixAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Flysystem\FilesystemProvider;
use Cwa\ApiBundle\Helper\ApiResourceRouteFinder;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Uploadable\UploadableFileManager;
use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\ContentIriResolver;
use Cwa\ApiBundle\Mcp\FileCopies;
use Cwa\ApiBundle\Mcp\HiddenContentChecker;
use Cwa\ApiBundle\Mcp\LiveChanges;
use Cwa\ApiBundle\Mcp\PageDataTypes;
use Cwa\ApiBundle\Mcp\PublishableComponents;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Cwa\ApiBundle\Mcp\ToolRefusedException;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactory;
use Cwa\ApiBundle\Metadata\PageDataMetadata;
use Cwa\ApiBundle\Metadata\PageDataPropertyMetadata;
use Cwa\ApiBundle\Metadata\Provider\PageDataMetadataProvider;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use Doctrine\Persistence\ManagerRegistry;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

abstract class ContentToolsTestCase extends ContentHealthDatabaseTestCase
{
    protected bool $isGranted = true;
    protected bool $isLive = false;
    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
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
        $pageDataProvider = new PageDataProvider(new RequestStack(), self::createStub(RouteRepository::class), $this->iriConverter, $metadataProvider, new AbstractPageDataRepository($this->registry), self::createStub(Security::class));

        return new HiddenContentChecker($this->registry, new ComponentPlacements($this->registry, $this->componentRelations, $pageDataProvider, new PublishableAttributeReader($this->registry)), $this->componentRelations, $this->publishableComponents());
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
        $names->method('create')->willReturn(new ResourceNameCollection([Page::class, AbstractComponent::class, DummyPublishableComponent::class, DummyComponent::class, DummyImageComponent::class, Collection::class, AnnouncementPageData::class, PageDataWithComponent::class]));

        return new ContentIriResolver(new ApiResourceRouteFinder($router), $iriConverter, $names, $this->resourceMetadata());
    }

    protected function resourceMetadata(): ResourceMetadataCollectionFactoryInterface
    {
        $metadata = self::createStub(ResourceMetadataCollectionFactoryInterface::class);
        $metadata->method('create')->willReturnCallback(static fn (string $class): ResourceMetadataCollection => new ResourceMetadataCollection($class, [
            (new ApiResource(shortName: (new \ReflectionClass($class))->getShortName()))->withOperations(new Operations(['get' => new Get(name: 'get')])),
        ]));

        return $metadata;
    }

    /**
     * @param list<string> $notWritten
     */
    protected function componentFields(?ManagerRegistry $registry = null, array $notWritten = []): ComponentFields
    {
        $properties = self::createStub(PropertyMetadataFactoryInterface::class);
        $properties->method('create')->willReturnCallback(static fn (string $class, string $property): ApiProperty => new ApiProperty(writable: \in_array($property, $notWritten, true) ? false : null));

        return new ComponentFields($registry ?? $this->registry, $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true), $properties, new PageDataMetadataFactory($this->registry, $this->resourceMetadata()));
    }

    protected function pageDataTypes(): PageDataTypes
    {
        return new PageDataTypes($this->iriResolver(), $this->componentFields(), $this->publishableComponents(), new RoutePrefixAttributeReader($this->registry), new PageRepository($this->registry), new AbstractPageDataRepository($this->registry));
    }

    protected function image(?string $path, ?string $content = null): string
    {
        $image = new DummyImageComponent();
        if (null !== $path) {
            $image->setFilename($path);
        }
        if (null !== $content) {
            $this->filesystem->write((string) $path, $content);
        }
        $this->persist($image);
        $this->entityManager->flush();

        return $this->iri($image);
    }

    protected function fileCopies(ContentApi $contentApi): FileCopies
    {
        $fileManager = self::createStub(UploadableFileManager::class);
        $fileManager->method('getStoredFilePaths')->willReturnCallback(static fn (DummyImageComponent $image): array => ['filename' => $image->getFilename()]);

        return new FileCopies(
            $contentApi,
            $this->iriResolver(),
            new UploadableAttributeReader($this->registry, true),
            $fileManager,
            new FilesystemProvider(new ServiceLocator(['local' => fn (): Filesystem => $this->filesystem])),
        );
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
