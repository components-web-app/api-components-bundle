<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\HttpCache;

use ApiPlatform\HttpCache\PurgerInterface;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\HttpCache\HttpCachePurger;
use Cwa\ApiBundle\HttpCache\HttpCacheTags;
use Cwa\ApiBundle\HttpCache\PublicContentPurger;
use Cwa\ApiBundle\HttpCache\PublicContentReader;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyRelationHolder;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

class PublicContentPurgerTest extends ContentHealthDatabaseTestCase
{
    /**
     * @var list<string>
     */
    private array $purged = [];
    private HttpCachePurger $httpCachePurger;
    private PublicContentPurger $purger;
    private TokenStorage $tokenStorage;
    private bool $isPurging = false;

    /**
     * @var list<class-string>
     */
    private array $classesWithNoResource = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken(new NullToken());
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, $this);
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        if ($this->isPurging) {
            $this->purger->beforeFlush($eventArgs->getObjectManager());
        }
    }

    public function test_hiding_a_parent_purges_the_routes_pages_manifests_collections_and_components_below_it(): void
    {
        $parent = $this->routedPage('/parent');
        $child = $this->routedPage('/child', $parent);
        $container = $this->placeOn($child);
        $contained = $this->placeIn($container);
        $pageData = $this->routedPageData('/data', $parent);
        $collection = $this->persist((new Collection())->setResourceIri(self::collectionIri(PageDataWithComponent::class)));
        $this->persist((new Collection())->setResourceIri('/other'));
        $other = $this->routedPage('/other');
        $this->placeOn($other);

        $purged = $this->purgedBy(static function () use ($parent): void {
            $parent->getRoute()->setLiveAt(null);
        });

        self::assertEqualsCanonicalizing([
            '/routes/parent', '/routes/child', '/routes/data', self::collectionIri(Route::class),
            $this->iri($parent), 'manifest:' . $this->iri($parent),
            $this->iri($child), 'manifest:' . $this->iri($child), self::collectionIri(Page::class),
            $this->iri($pageData), 'manifest:' . $this->iri($pageData), self::collectionIri(PageDataWithComponent::class),
            $this->iri($pageData->page), 'manifest:' . $this->iri($pageData->page),
            $this->iri($container), $this->iri($contained), $this->iri($pageData->component), $this->iri($pageData->publishableComponent), $this->iri($collection),
        ], $purged);
    }

    public function test_showing_a_parent_purges_its_routes_pages_manifests_and_collections_but_no_component(): void
    {
        $parent = $this->routedPage('/parent', live: false);
        $child = $this->routedPage('/child', $parent);
        $this->placeOn($child);

        $purged = $this->purgedBy(static function () use ($parent): void {
            $parent->getRoute()->setLiveAt(new \DateTimeImmutable('-1 day'));
        });

        self::assertEqualsCanonicalizing([
            '/routes/parent', '/routes/child', self::collectionIri(Route::class), self::collectionIri(Page::class),
            $this->iri($parent), 'manifest:' . $this->iri($parent), $this->iri($child), 'manifest:' . $this->iri($child),
        ], $purged);
    }

    public function test_clearing_a_parents_past_end_purges_its_routes_pages_manifests_and_collections_but_no_component(): void
    {
        $parent = $this->routedPage('/parent');
        $parent->getRoute()->setLiveUntil(new \DateTimeImmutable('-1 hour'));
        $child = $this->routedPage('/child', $parent);
        $this->placeOn($child);

        $purged = $this->purgedBy(static function () use ($parent): void {
            $parent->getRoute()->setLiveUntil(null);
        });

        self::assertEqualsCanonicalizing([
            '/routes/parent', '/routes/child', self::collectionIri(Route::class), self::collectionIri(Page::class),
            $this->iri($parent), 'manifest:' . $this->iri($parent), $this->iri($child), 'manifest:' . $this->iri($child),
        ], $purged);
    }

    public function test_a_page_that_stays_public_as_a_template_has_its_manifest_purged_when_its_route_is_hidden(): void
    {
        $template = $this->routedPage('/template');
        $component = $this->placeOn($template);
        $this->routedPageData('/data', template: $template);

        $purged = $this->purgedBy(static function () use ($template): void {
            $template->getRoute()->setLiveAt(null);
        });

        self::assertContains('/routes/template', $purged);
        self::assertContains('manifest:' . $this->iri($template), $purged);
        self::assertNotContains($this->iri($component), $purged);
    }

    /**
     * @return iterable<string, array{\Closure(Page, Page): mixed}>
     */
    public static function provideChangesThatHideAPage(): iterable
    {
        yield 'its route is scheduled' => [static fn (Page $page): Route => $page->getRoute()->setLiveAt(new \DateTimeImmutable('+1 day'))];
        yield 'its route is ended' => [static fn (Page $page): Route => $page->getRoute()->setLiveUntil(new \DateTimeImmutable('-1 hour'))];
        yield 'its route is renamed into a restricted path' => [static fn (Page $page): Route => $page->getRoute()->setPath('/members/page')];
        yield 'its route is unset' => [static fn (Page $page): Page => $page->setRoute(null)];
        yield 'it is moved under a draft page' => [static fn (Page $page, Page $draft): Page => $page->setParentPage($draft)];
    }

    /**
     * @param \Closure(Page, Page): mixed $change
     */
    #[DataProvider('provideChangesThatHideAPage')]
    public function test_a_pages_components_are_purged_when(\Closure $change): void
    {
        $page = $this->routedPage('/page');
        $component = $this->placeOn($page);
        $draft = $this->routedPage('/draft', live: false);

        self::assertContains($this->iri($component), $this->purgedBy(static function () use ($change, $page, $draft): void {
            $change($page, $draft);
        }));
    }

    /**
     * @return iterable<string, array{\Closure(Page): mixed}>
     */
    public static function provideChangesThatHideNothing(): iterable
    {
        yield 'a title' => [static fn (Page $page): Page => $page->setTitle('New')];
        yield 'another past date' => [static fn (Page $page): Route => $page->getRoute()->setLiveAt(new \DateTimeImmutable('-2 days'))];
        yield 'an end date in the future' => [static fn (Page $page): Route => $page->getRoute()->setLiveUntil(new \DateTimeImmutable('+1 day'))];
        yield 'a route name' => [static fn (Page $page): Route => $page->getRoute()->setName('new')];
    }

    /**
     * @param \Closure(Page): mixed $change
     */
    #[DataProvider('provideChangesThatHideNothing')]
    public function test_nothing_is_read_or_purged_for(\Closure $change): void
    {
        $page = $this->routedPage('/page');
        $this->placeOn($page);

        self::assertSame([], $this->purgedBy(static function () use ($change, $page): void {
            $change($page);
        }));
        self::assertSame([], array_values(array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))));
    }

    public function test_a_path_change_reads_nothing_without_route_security(): void
    {
        $page = $this->routedPage('/page');

        self::assertSame([], $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setPath('/members/page');
        }, routeSecurity: []));
        self::assertSame([], array_values(array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))));
    }

    public function test_route_security_is_decided_anonymously_and_the_writers_token_is_restored(): void
    {
        $page = $this->routedPage('/page');
        $token = $this->tokenStorage->getToken();

        $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setLiveAt(null);
        });

        self::assertNotNull($token);
        self::assertSame($token, $this->tokenStorage->getToken());
    }

    public function test_a_route_with_no_page_purges_nothing(): void
    {
        $route = $this->persist((new Route())->setPath('/redirect')->setName('redirect'));

        self::assertSame([], $this->purgedBy(static function () use ($route): void {
            $route->setLiveAt(null);
        }));
    }

    /**
     * @return iterable<string, array{\Closure(self, array<string, mixed>): void, list<string>}>
     */
    public static function provideRemovedPlacements(): iterable
    {
        yield 'a deleted position' => [static function (self $test, array $site): void {
            $test->entityManager->remove($site['position']);
        }, ['container', 'contained']];
        yield 'a position given another component' => [static function (self $test, array $site): void {
            $site['position']->component = $site['other'];
        }, ['container', 'contained', 'other']];
        yield 'a position moved to another group' => [static function (self $test, array $site): void {
            $site['position']->componentGroup = $site['otherGroup'];
        }, ['container', 'contained']];
        yield 'a re-sorted position' => [static function (self $test, array $site): void {
            $site['position']->sortValue = 5;
        }, []];
        yield 'a group taken off its page' => [static function (self $test, array $site): void {
            $site['page']->removeComponentGroup($site['group']);
        }, ['container', 'contained']];
        yield 'every group of a page replaced' => [static function (self $test, array $site): void {
            $site['page']->setComponentGroups([]);
        }, ['container', 'contained']];
        yield 'the groups of a page cleared' => [static function (self $test, array $site): void {
            $site['page']->getComponentGroups()->clear();
        }, ['container', 'contained']];
        yield 'the groups of a page cleared before they were loaded' => [static function (self $test, array $site): void {
            $test->entityManager->clear();
            $groups = $test->entityManager->find(Page::class, $site['page']->getId())->getComponentGroups();
            \assert($groups instanceof PersistentCollection);
            self::assertFalse($groups->isInitialized());
            $groups->clear();
        }, ['container', 'contained']];
        yield 'a group taken off one page and the groups of another cleared' => [static function (self $test, array $site): void {
            $site['page']->removeComponentGroup($site['group']);
            $site['pageOfOther']->getComponentGroups()->clear();
        }, ['container', 'contained', 'other']];
        yield 'a deleted group' => [static function (self $test, array $site): void {
            $test->entityManager->remove($site['group']);
        }, ['container', 'contained']];
        yield 'a deleted page' => [static function (self $test, array $site): void {
            $test->entityManager->remove($site['page']);
        }, ['container', 'contained']];
        yield 'a cleared page data property' => [static function (self $test, array $site): void {
            $site['pageData']->component = null;
        }, ['held']];
        yield 'a page data property given a component' => [static function (self $test, array $site): void {
            $site['pageData']->component = $site['container'];
        }, ['held', 'container', 'contained']];
        yield 'a component placed somewhere else too' => [static function (self $test, array $site): void {
            $test->position($site['otherGroup'], $site['container']);
        }, ['container', 'contained']];
        yield 'a new component placed' => [static function (self $test, array $site): void {
            $test->position($site['otherGroup'], new DummyComponent());
        }, []];
        yield 'new page data holding a component' => [static function (self $test, array $site): void {
            $pageData = new PageDataWithComponent();
            $pageData->page = $site['page'];
            $pageData->component = $site['container'];
            $test->persist($pageData);
        }, ['container', 'contained']];
        yield 'a group put on a page' => [static function (self $test, array $site): void {
            $site['otherPage']->addComponentGroup($site['group']);
        }, ['container', 'contained']];
        yield 'a group shared with a new draft' => [static function (self $test, array $site): void {
            $test->persist(new DummyPublishableComponent())->addComponentGroup($site['group']);
        }, []];
        yield 'an association emptied' => [static function (self $test, array $site): void {
            $site['dish']->photo = null;
        }, ['dish', 'container', 'contained', 'inDishPhotos']];
        yield 'an association given a component' => [static function (self $test, array $site): void {
            $site['dish']->photo = $site['other'];
        }, ['dish', 'container', 'contained', 'inDishPhotos', 'other']];
        yield 'a component taken out of a to-many association' => [static function (self $test, array $site): void {
            $site['dish']->photos->removeElement($site['inDishPhotos']);
        }, ['inDishPhotos']];
        yield 'a to-many association cleared' => [static function (self $test, array $site): void {
            $site['dish']->photos->clear();
        }, ['inDishPhotos']];
        yield 'an association given a component and a to-many association cleared' => [static function (self $test, array $site): void {
            $site['dish']->photo = $site['other'];
            $site['dish']->photos->clear();
        }, ['dish', 'container', 'contained', 'inDishPhotos', 'other']];
        yield 'a deleted component with associations' => [static function (self $test, array $site): void {
            $test->entityManager->remove($site['dish']);
        }, ['container', 'contained', 'inDishPhotos']];
        yield 'a new component whose association holds a component' => [static function (self $test, array $site): void {
            $dish = new DummyComponentWithRelations();
            $dish->photos->add($site['container']);
            $test->persist($dish);
        }, ['container', 'contained']];
        yield 'another field of a component with associations' => [static function (self $test, array $site): void {
            $site['dish']->uiComponent = 'Other';
        }, []];
        yield 'deleted page data' => [static function (self $test, array $site): void {
            $test->entityManager->remove($site['pageData']);
        }, ['held', 'heldPublishable']];
    }

    /**
     * @param \Closure(self, array<string, mixed>): void $change
     * @param list<string>                               $expected
     */
    #[DataProvider('provideRemovedPlacements')]
    public function test_the_components_purged_after(\Closure $change, array $expected): void
    {
        $page = $this->page();
        $container = $this->placeOn($page);
        $pageData = $this->pageData();
        $pageOfOther = $this->page();
        $site = [
            'page' => $page,
            'group' => $page->getComponentGroups()->first(),
            'container' => $container,
            'contained' => $this->placeIn($container),
            'other' => $this->placeOn($pageOfOther),
            'pageOfOther' => $pageOfOther,
            'otherPage' => $this->page(),
            'dish' => $this->persist(new DummyComponentWithRelations()),
            'inDishPhotos' => $this->persist(new DummyComponent()),
            'otherGroup' => $this->group('other'),
            'pageData' => $pageData,
            'held' => $pageData->component,
            'heldPublishable' => $pageData->publishableComponent,
        ];
        $site['dish']->photo = $container;
        $site['dish']->photos->add($site['inDishPhotos']);
        $this->entityManager->flush();
        $this->entityManager->refresh($site['group']);
        $site['position'] = $site['group']->componentPositions->first();

        $purged = $this->purgedBy(function () use ($change, $site): void {
            $change($this, $site);
        });

        self::assertEqualsCanonicalizing(array_map(fn (string $name): string => $this->iri($site[$name]), $expected), $purged);
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function providePublicationDateChanges(): iterable
    {
        yield 'unpublished' => ['-1 day', null, true];
        yield 'rescheduled to the future' => ['-1 day', '+1 day', true];
        yield 'given another past date' => ['-1 day', '-2 days', false];
        yield 'published' => ['+1 day', '-1 day', false];
    }

    #[DataProvider('providePublicationDateChanges')]
    public function test_a_component_that_stops_being_published_is_purged_with_what_it_holds(string $from, ?string $to, bool $purges): void
    {
        $page = $this->page();
        $group = $this->group('group-' . $page->getId());
        $page->addComponentGroup($group);
        $container = new DummyPublishableComponent();
        $container->setPublishedAt(new \DateTime($from));
        $this->position($group, $container);
        $contained = $this->placeIn($container);
        $deeper = $this->placeIn($contained);
        $this->entityManager->flush();

        $purged = $this->purgedBy(static function () use ($container, $to): void {
            $container->setPublishedAt(null === $to ? null : new \DateTime($to));
        });

        self::assertEqualsCanonicalizing($purges ? array_map($this->iri(...), [$container, $contained, $deeper]) : [], $purged);
    }

    public function test_nothing_is_read_for_a_cleared_association_that_holds_no_content(): void
    {
        $holder = $this->persist(new DummyRelationHolder());
        $this->entityManager->flush();
        $this->entityManager->clear();
        $holder = $this->entityManager->find(DummyRelationHolder::class, $holder->getId());
        $users = $this->entityManager->getClassMetadata(DummyRelationHolder::class)->getFieldValue($holder, 'embeddableUsers');
        \assert($users instanceof PersistentCollection);

        self::assertSame([], $this->purgedBy(static function () use ($users): void {
            $users->clear();
        }));
        self::assertNotSame([], $this->queryLogger->queries);
        self::assertSame([], array_values(array_filter($this->queryLogger->queries, static fn (string $query): bool => str_starts_with($query, 'SELECT'))));
    }

    public function test_hiding_a_page_purges_what_the_associations_of_its_components_and_their_drafts_hold(): void
    {
        $page = $this->routedPage('/page');
        $group = $this->group('group');
        $page->addComponentGroup($group);
        $dish = new DummyComponentWithRelations();
        $this->position($group, $dish);
        $dish->photo = $this->persist(new DummyComponent());
        $inside = $this->placeIn($dish->photo);
        $draft = $this->persist((new DummyComponentWithRelations())->setPublishedResource($dish));
        $draft->photo = $this->persist(new DummyComponent());

        $purged = $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setLiveAt(null);
        });

        self::assertContains($this->iri($dish->photo), $purged);
        self::assertContains($this->iri($inside), $purged);
        self::assertContains($this->iri($draft->photo), $purged);
    }

    public function test_a_component_inside_itself_is_purged_once(): void
    {
        $page = $this->routedPage('/page');
        $component = $this->placeOn($page);
        $group = $this->group('cycle');
        $component->addComponentGroup($group);
        $this->position($group, $component);

        $purged = $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setLiveAt(null);
        });

        self::assertContains($this->iri($component), $purged);
    }

    public function test_more_components_than_fit_in_one_list_of_ids_are_all_purged(): void
    {
        $parent = $this->routedPage('/parent');
        $expected = [];
        for ($i = 0; $i < 5; ++$i) {
            $expected[] = $this->iri($this->placeIn($this->placeOn($this->routedPage('/child-' . $i, $parent))));
            $expected[] = $this->iri($this->routedPageData('/data-' . $i, $parent)->component);
        }

        $purged = $this->purgedBy(static function () use ($parent): void {
            $parent->getRoute()->setLiveAt(null);
        }, chunkSize: 2);

        self::assertSame([], array_values(array_diff($expected, $purged)));
    }

    public function test_a_component_class_that_is_not_a_resource_is_purged_by_the_iri_of_its_resource_parent_and_one_with_no_iri_is_left_out(): void
    {
        $page = $this->routedPage('/page');
        $component = $this->placeOn($page);
        $this->classesWithNoResource = [DummyComponent::class];

        $purged = $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setLiveAt(null);
        });

        self::assertContains(\sprintf('/%s/%s', AbstractComponent::class, $component->getId()), $purged);

        $this->classesWithNoResource = [DummyComponent::class, AbstractComponent::class];
        $purged = $this->purgedBy(static function () use ($page): void {
            $page->setRoute(null);
            $page->removeComponentGroup($page->getComponentGroups()->first());
        });

        self::assertSame([], $purged);
    }

    public function test_nothing_is_read_when_there_is_no_cache_to_purge(): void
    {
        $page = $this->routedPage('/page');
        $this->placeOn($page);

        self::assertSame([], $this->purgedBy(static function () use ($page): void {
            $page->getRoute()->setLiveAt(null);
        }, withPurger: false));
        self::assertSame([], array_values(array_filter($this->queryLogger->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))));
    }

    public function test_a_reset_after_a_flush_that_never_completed_leaves_nothing_for_the_next_one(): void
    {
        $page = $this->routedPage('/page');
        $this->placeOn($page);
        $this->entityManager->flush();
        $this->createPurger();
        $page->getRoute()->setLiveAt(null);
        $page->removeComponentGroup($page->getComponentGroups()->first());
        $this->entityManager->getUnitOfWork()->computeChangeSets();
        $this->purger->beforeFlush($this->entityManager);

        $this->purger->reset();
        $this->queryLogger->queries = [];
        $this->purger->afterFlush($this->entityManager);
        $this->httpCachePurger->propagate();

        self::assertSame([], $this->purged);
        self::assertSame([], $this->queryLogger->queries);
    }

    /**
     * @param \Closure(): void                                  $change
     * @param list<array{route: string, security: string}>|null $routeSecurity
     *
     * @return list<string>
     */
    private function purgedBy(\Closure $change, ?array $routeSecurity = null, int $chunkSize = PublicContentReader::CHUNK_SIZE, bool $withPurger = true): array
    {
        $this->entityManager->flush();
        $this->createPurger($routeSecurity, $chunkSize, $withPurger);
        $this->purged = [];

        $this->isPurging = true;
        $change();
        $this->queryLogger->queries = [];
        $this->entityManager->flush();
        $this->isPurging = false;
        $this->purger->afterFlush($this->entityManager);
        $this->httpCachePurger->propagate();

        return $this->purged;
    }

    /**
     * @param list<array{route: string, security: string}>|null $routeSecurity
     */
    private function createPurger(?array $routeSecurity = null, int $chunkSize = PublicContentReader::CHUNK_SIZE, bool $withPurger = true): void
    {
        $httpCachePurger = $this->createStub(PurgerInterface::class);
        $httpCachePurger->method('purge')->willReturnCallback(function (array $tags): void {
            array_push($this->purged, ...$tags);
        });
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(static fn (object|string $resource, int $referenceType, ?Operation $operation, array $context): string => match (true) {
            $resource instanceof Route => '/routes' . $resource->getPath(),
            $operation instanceof CollectionOperationInterface => self::collectionIri($resource),
            $operation?->getClass() !== $resource => throw new InvalidArgumentException('The operation names another class.'),
            default => \sprintf('/%s/%s', $resource, $context['uri_variables']['id']),
        });
        $resourceClassResolver = $this->createStub(ResourceClassResolverInterface::class);
        $resourceClassResolver->method('isResourceClass')->willReturnCallback(fn (string $class): bool => !\in_array($class, $this->classesWithNoResource, true));
        $accessChecker = $this->createStub(ResourceAccessCheckerInterface::class);
        $accessChecker->method('isGranted')->willReturnCallback(fn (string $class, string $expression): bool => Route::class === $class && ('public' === $expression || null !== $this->tokenStorage->getToken()));

        $this->httpCachePurger = new HttpCachePurger(new HttpCacheTags($iriConverter, $resourceClassResolver), $withPurger ? $httpCachePurger : null);
        $this->purger = new PublicContentPurger(
            $this->httpCachePurger,
            new PublicContentReader($accessChecker, $this->tokenStorage, $routeSecurity ?? [['route' => '/*', 'security' => 'public'], ['route' => '/members*', 'security' => 'members']], $chunkSize),
            $iriConverter,
            $resourceClassResolver,
            $this->componentRelations,
            $this->publishableAttributeReader,
        );
    }

    private static function collectionIri(string $class): string
    {
        return '/' . $class;
    }

    private function routedPage(string $path, ?Page $parent = null, bool $live = true): Page
    {
        $page = $this->page();
        $page->setParentPage($parent);
        $this->route($page, $path, $live);

        return $page;
    }

    private function routedPageData(string $path, ?Page $parent = null, ?Page $template = null): PageDataWithComponent
    {
        $pageData = $this->pageData($template);
        $pageData->setParentPage($parent);
        $this->route($pageData, $path, true);

        return $pageData;
    }

    private function pageData(?Page $template = null): PageDataWithComponent
    {
        $pageData = new PageDataWithComponent();
        $pageData->page = $template ?? $this->page();
        $pageData->component = $this->persist(new DummyComponent());
        $pageData->publishableComponent = $this->persist(new DummyPublishableComponent());

        return $this->persist($pageData);
    }

    private function route(AbstractPage $page, string $path, bool $live): void
    {
        $route = (new Route())->setPath($path)->setName($path)->setLiveAt($live ? new \DateTimeImmutable('-1 day') : null);
        $page instanceof Page ? $route->setPage($page) : $route->setPageData($page);
        $page->setRoute($this->persist($route));
    }

    private function placeOn(Page $page): DummyComponent
    {
        $group = $this->group('group-' . $page->getId());
        $page->addComponentGroup($group);

        return $this->placeInGroup($group);
    }

    private function placeIn(AbstractComponent $container): DummyComponent
    {
        $group = $this->group('group-' . $container->getId());
        $container->addComponentGroup($group);

        return $this->placeInGroup($group);
    }

    private function placeInGroup(ComponentGroup $group): DummyComponent
    {
        $component = new DummyComponent();
        $this->position($group, $component);

        return $component;
    }
}
