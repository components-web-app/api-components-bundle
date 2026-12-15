<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Event\ChangeHistoryRestoreEvent;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class AssistantRestoreGuard
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RequestStack $requestStack,
        private ManagerRegistry $registry,
        private IriConverterInterface $iriConverter,
        private PublishableAttributeReader $publishableAttributeReader,
        private LiveChanges $liveChanges,
        private HiddenContentChecker $hiddenContentChecker,
        private ComponentFields $componentFields,
        private PublishableComponents $publishableComponents,
        private ContentIriResolver $iriResolver,
    ) {
    }

    public function __invoke(ChangeHistoryRestoreEvent $event): void
    {
        if (!$this->isAssistant()) {
            return;
        }
        $this->assertAssistantMayWrite($event->resource, $event->write, $event->isDate);
        $this->assertLiveChangesAllowed($event->resource, $event->target, $event->write, $event->isDate);
    }

    private function isAssistant(): bool
    {
        return $this->tokenStorage->getToken() instanceof AssistantToken
            || ToolGate::ENDPOINT_ROUTE === $this->requestStack->getMainRequest()?->attributes->get('_route');
    }

    /**
     * @param array<string, mixed> $write
     */
    private function assertAssistantMayWrite(object $resource, array $write, bool $isDate): void
    {
        if ($resource instanceof AbstractComponent) {
            $refused = $this->componentFields->refused($resource::class, $isDate ? [] : array_keys($write));
            if ([] !== $refused) {
                throw new AccessDeniedHttpException(\sprintf('An assistant cannot write %s, so it cannot restore this version.', implode(', ', $refused)));
            }
            if ($resource instanceof Collection && \is_string($write['resourceIri'] ?? null)) {
                self::refuse(fn () => $this->iriResolver->assertListsContent($write['resourceIri']));
            }
        }
        if (!$this->publishableComponents->isPublishable($resource)) {
            return;
        }
        self::refuse(fn () => $this->publishableComponents->assertWritesDrafts($resource));
        if (!$isDate) {
            self::refuse(fn () => $this->publishableComponents->assertNotScheduled($resource));
        }
    }

    private static function refuse(\Closure $check): void
    {
        try {
            $check();
        } catch (ToolRefusedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }
    }

    /**
     * @param array<string, mixed> $write
     */
    private function assertLiveChangesAllowed(object $resource, object $target, array $write, bool $isDate): void
    {
        if ($this->liveChanges->isAllowed()) {
            return;
        }
        if (!$isDate && !$this->isLive($resource) && !$this->restoresVisibleState($resource, $write) && !$this->takesComponentOutOfPlace($target, $write) && !$this->leavesLayoutOnNoPage($target, $write)) {
            return;
        }

        throw new AccessDeniedHttpException('Restoring this version would change what visitors see. This needs the permission to make live changes, which the admin turns on for this assistant in the CMS.');
    }

    /**
     * @param array<string, mixed> $write
     */
    private function leavesLayoutOnNoPage(object $target, array $write): bool
    {
        if (!$target instanceof Page || !\array_key_exists('layout', $write) || !$target->layout instanceof Layout || $write['layout'] === $this->iriConverter->getIriFromResource($target->layout)) {
            return false;
        }
        $entityManager = $this->entityManager(Page::class);

        return 0 === (int) $entityManager->createQueryBuilder()
            ->select('COUNT(page.id)')
            ->from(Page::class, 'page')
            ->where('page.layout = :layout')
            ->andWhere('page <> :page')
            ->setParameter('layout', $target->layout)
            ->setParameter('page', $target)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array<string, mixed> $write
     */
    private function takesComponentOutOfPlace(object $target, array $write): bool
    {
        $entityManager = $this->entityManager($target::class);
        $metadata = $entityManager->getClassMetadata($target::class);
        foreach (array_keys($write) as $field) {
            if ($metadata->hasAssociation($field) && $metadata->isSingleValuedAssociation($field) && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true) && \is_object($metadata->getFieldValue($target, $field))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $write
     */
    private function restoresVisibleState(object $resource, array $write): bool
    {
        if ($resource instanceof AbstractPage) {
            return $this->restoresVisiblePage($write);
        }
        if (!$resource instanceof ComponentPosition || !\is_string($write['componentGroup'] ?? null)) {
            return false;
        }
        $group = $this->resource($write['componentGroup']);

        return !$group instanceof ComponentGroup || !$this->hiddenContentChecker->isGroupHidden($group);
    }

    /**
     * @param array<string, mixed> $write
     */
    private function restoresVisiblePage(array $write): bool
    {
        if (\array_key_exists('parentPage', $write) || \array_key_exists('parentPageData', $write) || true === ($write['isReachableWithoutRoute'] ?? null)) {
            return true;
        }
        if (!\is_string($write['route'] ?? null)) {
            return false;
        }
        $route = $this->resource($write['route']);

        return !$route instanceof Route || null !== $route->getLiveAt();
    }

    private function isLive(object $resource): bool
    {
        if ($this->publishableAttributeReader->isConfigured($resource)) {
            return false;
        }

        return match (true) {
            $resource instanceof AbstractComponent => !$this->hiddenContentChecker->isComponentHidden($resource),
            $resource instanceof ComponentGroup => !$this->hiddenContentChecker->isGroupHidden($resource),
            $resource instanceof ComponentPosition => null !== $resource->componentGroup && !$this->hiddenContentChecker->isGroupHidden($resource->componentGroup),
            $resource instanceof AbstractPage => !$this->hiddenContentChecker->isPageHidden($resource),
            default => true,
        };
    }

    private function resource(string $iri): ?object
    {
        try {
            $reference = $this->iriConverter->getResourceFromIri($iri, ['fetch_data' => false]);
        } catch (ExceptionInterface) {
            return null;
        }
        $entityManager = $this->entityManager($reference::class);
        $metadata = $entityManager->getClassMetadata($reference::class);

        try {
            $entity = $entityManager->find($metadata->getName(), $metadata->getIdentifierValues($reference));
            if (null !== $entity) {
                $entityManager->initializeObject($entity);
            }
        } catch (EntityNotFoundException) {
            return null;
        }

        return $entity;
    }

    /**
     * @param class-string $class
     */
    private function entityManager(string $class): EntityManagerInterface
    {
        $entityManager = $this->registry->getManagerForClass($class);

        return $entityManager instanceof EntityManagerInterface ? $entityManager : throw new \LogicException(\sprintf('No Doctrine ORM entity manager manages %s.', $class));
    }
}
