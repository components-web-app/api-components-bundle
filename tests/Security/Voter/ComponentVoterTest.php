<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Security\Voter;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Route\RouteReachabilityResolver;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Security\Voter\ComponentVoter;
use Cwa\ApiBundle\Security\Voter\RouteVoter;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class ComponentVoterTest extends ContentHealthDatabaseTestCase
{
    public function test_a_component_on_a_routed_page_is_granted_whichever_other_pages_it_is_also_on(): void
    {
        $routedPage = $this->pageWith(new Route());
        $routelessPage = $this->pageWith(null);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->component([$routedPage], [$routelessPage]), $routedPage));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->component([$routelessPage], [$routedPage]), $routedPage));
    }

    public function test_a_component_only_on_routeless_pages_is_denied(): void
    {
        $routedPage = $this->pageWith(new Route());

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->component([$this->pageWith(null)], [$this->pageWith(null)]), $routedPage));
    }

    public function test_a_component_in_a_cycle_held_in_the_database_reaches_the_page_above_it(): void
    {
        $routedPage = $this->pageWith(new Route());
        $container = $this->component([$routedPage]);
        $child = new DummyComponent();
        $this->place($this->groupOwnedBy($container), $child);
        $this->place($this->groupOwnedBy($child), $container);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($child, $routedPage));
    }

    public function test_a_cycle_held_in_the_database_with_no_page_ends_and_abstains_to_public(): void
    {
        $container = new DummyComponent();
        $child = new DummyComponent();
        $this->place($this->groupOwnedBy($container), $child);
        $this->place($this->groupOwnedBy($child), $container);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($child, $this->pageWith(new Route())));
    }

    public function test_a_cycle_held_in_the_database_on_routeless_pages_only_is_denied(): void
    {
        $container = $this->component([$this->pageWith(null)]);
        $child = new DummyComponent();
        $this->place($this->groupOwnedBy($container), $child);
        $this->place($this->groupOwnedBy($child), $container);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($child, $this->pageWith(new Route())));
    }

    public function test_a_component_in_a_layout_used_by_a_routed_page_is_granted(): void
    {
        $routedPage = $this->pageWith(new Route());
        $layout = $this->layout();
        $routedPage->layout = $layout;
        $group = $this->group('layout');
        $layout->addComponentGroup($group);
        $component = $this->component([$this->pageWith(null)]);
        $this->place($group, $component);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($component, $routedPage));
    }

    public function test_a_group_reached_twice_does_not_stop_the_walk(): void
    {
        $routedPage = $this->pageWith(new Route());
        $routelessGroup = $this->groupOnPages([$this->pageWith(null)]);
        $routedGroup = $this->groupOnPages([$routedPage]);
        $component = new DummyComponent();
        $this->place($routelessGroup, $component);
        $this->place($routelessGroup, $component);
        $this->place($routedGroup, $component);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($component, $routedPage));
    }

    public function test_a_vote_on_another_attribute_or_subject_abstains(): void
    {
        $voter = $this->voter($this->pageDataProvider());

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), new DummyComponent(), [RouteVoter::READ_ROUTE]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new NullToken(), new \stdClass(), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_vote_outside_a_request_is_granted(): void
    {
        $voter = $this->voter($this->pageDataProvider(), requestStack: new RequestStack());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $this->component([$this->pageWith(null)]), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_on_a_routeless_template_used_by_reachable_page_data_is_granted(): void
    {
        $voter = $this->voter($this->pageDataProvider(pageDataUsingItsPages: [new PageData()]), subRequestKernel: $this->reachableKernel());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $this->component([$this->pageWith(null)]), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_on_a_routeless_template_used_only_by_unreachable_page_data_falls_through_to_the_routable_security(): void
    {
        $component = $this->component([$this->pageWith(null)]);
        $provider = $this->pageDataProvider(pageDataUsingItsPages: [new PageData()]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter($provider, subRequestKernel: $this->unreachableKernel())->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter($provider, subRequestKernel: $this->unreachableKernel(), granted: true)->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_in_no_page_is_never_looked_up_by_page_template(): void
    {
        $pageDataProvider = $this->createMock(PageDataProvider::class);
        $pageDataProvider->method('findPageDataHolding')->willReturn([]);
        $pageDataProvider->expects(self::never())->method('findPageDataResourcesByPages');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter($pageDataProvider)->vote(new NullToken(), $this->stored(new DummyComponent()), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_held_by_reachable_page_data_is_granted(): void
    {
        $voter = $this->voter($this->pageDataProvider([new PageData()]), subRequestKernel: $this->reachableKernel());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $this->stored(new DummyComponent()), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_held_only_by_unreachable_page_data_falls_through_to_the_routable_security(): void
    {
        $provider = $this->pageDataProvider([new PageData()]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter($provider, subRequestKernel: $this->unreachableKernel())->vote(new NullToken(), $this->stored(new DummyComponent()), [ComponentVoter::READ_COMPONENT]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter($provider, subRequestKernel: $this->unreachableKernel(), granted: true)->vote(new NullToken(), $this->stored(new DummyComponent()), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_held_only_by_a_component_that_is_not_published_falls_through_to_the_routable_security(): void
    {
        $container = new DummyPublishableComponent();
        $routedPage = $this->pageWith(new Route());
        $this->placeOnPages($container, [$routedPage]);
        $component = new DummyComponent();
        $this->place($this->groupOwnedBy($container), $component);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter($this->pageDataProvider(), $routedPage)->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter($this->pageDataProvider(), $routedPage, granted: true)->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_component_only_on_routeless_pages_is_granted_when_no_routable_security_is_configured(): void
    {
        $voter = $this->voter($this->pageDataProvider(), securityStr: null);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $this->component([$this->pageWith(null)]), [ComponentVoter::READ_COMPONENT]));
    }

    public function test_a_draft_is_judged_by_the_pages_of_its_published_component(): void
    {
        $routedPage = $this->pageWith(new Route());
        $published = new DummyPublishableComponent();
        $this->placeOnPages($published, [$routedPage]);
        $draft = new DummyPublishableComponent();
        $this->placeOnPages($draft, [$this->pageWith(null)]);

        $voter = $this->voter($this->pageDataProvider(), $routedPage, registry: $this->registryReturning($published), isActivePublishedAt: false);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $draft, [ComponentVoter::READ_COMPONENT]));
    }

    public function test_an_active_publishable_component_is_judged_by_its_own_pages(): void
    {
        $routedPage = $this->pageWith(new Route());
        $published = new DummyPublishableComponent();
        $this->placeOnPages($published, [$routedPage]);
        $component = new DummyPublishableComponent();
        $this->placeOnPages($component, [$this->pageWith(null)]);

        $voter = $this->voter($this->pageDataProvider(), $routedPage, registry: $this->registryReturning($published));

        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
    }

    public function test_an_inactive_publishable_component_with_no_published_version_is_judged_by_its_own_pages(): void
    {
        $routedPage = $this->pageWith(new Route());
        $component = new DummyPublishableComponent();
        $this->placeOnPages($component, [$routedPage]);

        $voter = $this->voter($this->pageDataProvider(), $routedPage, registry: $this->registryReturning(null), isActivePublishedAt: false);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]));
    }

    /**
     * @param list<Page> $pages
     */
    private function placeOnPages(AbstractComponent $component, array $pages): void
    {
        $this->place($this->groupOnPages($pages), $component);
    }

    /**
     * @param list<Page> $pages
     */
    private function groupOnPages(array $pages): ComponentGroup
    {
        $group = $this->group('group-' . bin2hex(random_bytes(4)));
        foreach ($pages as $page) {
            $page->addComponentGroup($group);
        }

        return $group;
    }

    private function groupOwnedBy(AbstractComponent $owner): ComponentGroup
    {
        $group = $this->group('group-' . bin2hex(random_bytes(4)));
        $this->persist($owner)->addComponentGroup($group);

        return $group;
    }

    private function place(ComponentGroup $group, AbstractComponent $component): void
    {
        $this->position($group, $component);
        $this->entityManager->flush();
    }

    private function vote(AbstractComponent $component, Page $routedPage): int
    {
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataHolding')->willReturn([]);
        $pageDataProvider->method('findPageDataResourcesByPages')->willReturn([]);

        return $this->voter($pageDataProvider, $routedPage)->vote(new NullToken(), $component, [ComponentVoter::READ_COMPONENT]);
    }

    private function voter(
        PageDataProvider $pageDataProvider,
        ?Page $routedPage = null,
        ?HttpKernelInterface $subRequestKernel = null,
        bool $granted = false,
        ?string $securityStr = "is_granted('ROLE_ADMIN')",
        ?ManagerRegistry $registry = null,
        bool $isActivePublishedAt = true,
        ?RequestStack $requestStack = null,
    ): ComponentVoter {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute, mixed $subject) => null !== $routedPage && $subject === $routedPage->getRoute());
        $accessChecker = $this->createStub(ResourceAccessCheckerInterface::class);
        $accessChecker->method('isGranted')->willReturn($granted);
        $publishableStatusChecker = $this->createStub(PublishableStatusChecker::class);
        $publishableStatusChecker->method('getAttributeReader')->willReturn(new PublishableAttributeReader($this->createStub(ManagerRegistry::class)));
        $publishableStatusChecker->method('isActivePublishedAt')->willReturn($isActivePublishedAt);
        if (null === $requestStack) {
            $requestStack = new RequestStack();
            $requestStack->push(Request::create('/component/dummy_components/1'));
        }
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturn('/page_data/page_datas/1');

        return new ComponentVoter(
            $pageDataProvider,
            $iriConverter,
            new SubRequestKernel($subRequestKernel ?? $this->createStub(HttpKernelInterface::class)),
            $requestStack,
            $publishableStatusChecker,
            $registry ?? $this->createStub(ManagerRegistry::class),
            new RouteReachabilityResolver($this->createStub(ManagerRegistry::class), $security),
            new ComponentPlacements($this->registry, $this->componentRelations, $pageDataProvider, new PublishableAttributeReader($this->registry)),
            $accessChecker,
            $securityStr,
        );
    }

    private function reachableKernel(): HttpKernelInterface
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new Response());

        return $kernel;
    }

    private function unreachableKernel(): HttpKernelInterface
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willThrowException(new AccessDeniedHttpException());

        return $kernel;
    }

    /**
     * @param list<PageData> $pageDataHoldingTheComponent
     * @param list<PageData> $pageDataUsingItsPages
     */
    private function pageDataProvider(array $pageDataHoldingTheComponent = [], array $pageDataUsingItsPages = []): PageDataProvider
    {
        $pageDataProvider = $this->createStub(PageDataProvider::class);
        $pageDataProvider->method('findPageDataHolding')->willReturn(array_map(static fn (PageData $pageData): array => ['pageData' => $pageData, 'components' => []], $pageDataHoldingTheComponent));
        $pageDataProvider->method('findPageDataResourcesByPages')->willReturn($pageDataUsingItsPages);

        return $pageDataProvider;
    }

    private function registryReturning(?object $publishedResource): ManagerRegistry
    {
        $classMetadata = $this->createStub(ClassMetadata::class);
        $classMetadata->method('getFieldValue')->willReturnCallback(static fn (object $object, string $field) => 'publishedResource' === $field ? $publishedResource : null);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getClassMetadata')->willReturn($classMetadata);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        return $registry;
    }

    /**
     * @param list<Page> ...$pagesPerGroup
     */
    private function component(array ...$pagesPerGroup): DummyComponent
    {
        $component = new DummyComponent();
        foreach ($pagesPerGroup as $pages) {
            $this->placeOnPages($component, $pages);
        }

        return $component;
    }

    private function pageWith(?Route $route): Page
    {
        $page = $this->page();
        if ($route) {
            $path = '/' . $page->reference;
            $page->setRoute($this->persist($route->setPath($path)->setName($path)));
        }

        return $this->stored($page);
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function stored(object $entity): object
    {
        $this->persist($entity);
        $this->entityManager->flush();

        return $entity;
    }
}
