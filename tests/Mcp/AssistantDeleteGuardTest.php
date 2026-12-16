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

use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Mcp\AssistantContext;
use Silverback\ApiComponentsBundle\Mcp\AssistantDeleteGuard;
use Silverback\ApiComponentsBundle\Mcp\ToolGate;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

#[CoversClass(AssistantDeleteGuard::class)]
final class AssistantDeleteGuardTest extends TestCase
{
    use PublishableDatabaseTrait;

    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
        $this->requestStack = new RequestStack();
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, new AssistantDeleteGuard(new AssistantContext($this->requestStack, new TokenStorage()), new PublishableAttributeReader($this->registry)));
    }

    public function test_anything_may_be_deleted_outside_the_mcp_endpoint(): void
    {
        $component = $this->persisted(new DummyComponent());
        $id = $component->getId();
        $this->requestStack->push(self::request('_mcp_endpoint_default'));
        $this->requestStack->push(self::request(ToolGate::ENDPOINT_ROUTE));

        $this->entityManager->remove($component);
        $this->entityManager->flush();

        self::assertNull($this->entityManager->find(DummyComponent::class, $id));
    }

    public function test_a_flush_at_the_mcp_endpoint_deletes_nothing(): void
    {
        $component = $this->persisted(new DummyComponent());
        $this->requestStack->push(self::request(ToolGate::ENDPOINT_ROUTE));
        $this->entityManager->remove($component);

        $this->expectExceptionObject(new AccessDeniedHttpException('Assistants cannot delete anything, and this change would delete a DummyComponent. An admin has to make it in the CMS.'));
        $this->entityManager->flush();
    }

    public function test_a_draft_is_deleted_only_by_the_publish_of_its_own_component(): void
    {
        [$published, $draft] = $this->persistPublishedWithDraft(new \DateTime('-1 day'), null);
        [, $otherDraft] = $this->persistPublishedWithDraft(new \DateTime('-1 day'), null);
        $this->requestStack->push(self::request(ToolGate::ENDPOINT_ROUTE));

        $draft->setPublishedResource(null);
        $published->reference = 'draft';
        $draftId = $draft->getId();
        $this->entityManager->remove($draft);
        $this->entityManager->flush();
        self::assertNull($this->entityManager->find(DummyPublishableComponent::class, $draftId));

        $this->entityManager->clear();
        $this->entityManager->find(DummyPublishableComponent::class, $published->getId())->reference = 'again';
        $otherDraft = $this->entityManager->find(DummyPublishableComponent::class, $otherDraft->getId());
        $otherDraft->setPublishedResource(null);
        $this->entityManager->remove($otherDraft);
        $this->expectExceptionObject(new AccessDeniedHttpException('Assistants cannot delete anything, and this change would delete a DummyPublishableComponent. An admin has to make it in the CMS.'));
        $this->entityManager->flush();
    }

    public function test_the_contents_of_a_collection_are_not_deleted(): void
    {
        $group = new ComponentGroup();
        $group->reference = 'g';
        $group->location = 'g';
        $group->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $component = $this->persisted(new DummyComponent());
        $component->addComponentGroup($group);
        $this->entityManager->persist($group);
        $this->entityManager->flush();
        $this->requestStack->push(self::request(ToolGate::ENDPOINT_ROUTE));

        $component->getComponentGroups()->clear();

        $this->expectExceptionObject(new AccessDeniedHttpException('Assistants cannot delete anything, and this change would delete the contents of a collection. An admin has to make it in the CMS.'));
        $this->entityManager->flush();
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    private function persisted(object $entity): object
    {
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        return $entity;
    }

    private static function request(string $route): Request
    {
        $request = new Request();
        $request->attributes->set('_route', $route);

        return $request;
    }
}
