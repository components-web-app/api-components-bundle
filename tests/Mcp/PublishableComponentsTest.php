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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Mcp\PublishableComponents;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;

#[CoversClass(PublishableComponents::class)]
final class PublishableComponentsTest extends ContentToolsTestCase
{
    public function test_the_class_decides_whether_there_are_drafts_and_where_the_date_is(): void
    {
        $components = $this->publishableComponents();

        self::assertTrue($components->isPublishable(DummyPublishableComponent::class));
        self::assertFalse($components->isPublishable(new DummyComponent()));
        self::assertSame('publishedAt', $components->publicationField(DummyPublishableComponent::class));
        self::assertSame('customPublishedAt', $components->publicationField(DummyPublishableCustomComponent::class));
    }

    public function test_only_a_caller_whose_write_is_a_draft_may_write(): void
    {
        $this->publishableComponents()->assertWritesDrafts(DummyPublishableComponent::class);

        $this->isGranted = false;
        self::assertRefused(403, 'You may not edit drafts of this component', fn () => $this->publishableComponents()->assertWritesDrafts(DummyPublishableComponent::class));
    }

    public function test_the_published_version_is_found_from_the_draft_only(): void
    {
        $published = new DummyPublishableComponent();
        $draft = (new DummyPublishableComponent())->setPublishedResource($published);

        self::assertSame($published, $this->publishableComponents()->publishedVersion($draft));
        self::assertNull($this->publishableComponents()->publishedVersion($published));
        self::assertNull($this->publishableComponents()->publishedVersion(new DummyComponent()));
    }

    public static function schedules(): iterable
    {
        yield 'a component never published' => [null, null, false];
        yield 'a published component' => ['-1 day', null, false];
        yield 'a scheduled component' => ['+1 day', null, true];
        yield 'a draft with no date' => ['-1 day', 'none', false];
        yield 'a scheduled draft' => ['-1 day', '+1 day', true];
        yield 'a due draft not merged yet' => ['-1 day', '-1 hour', true];
    }

    #[DataProvider('schedules')]
    public function test_a_component_that_will_publish_itself_is_refused(?string $publishedAt, ?string $draftPublishedAt, bool $isRefused): void
    {
        $component = new DummyPublishableComponent();
        $component->reference = 'published';
        $component->setPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        $targets = [$this->persist($component)];
        if (null !== $draftPublishedAt) {
            $draft = new DummyPublishableComponent();
            $draft->reference = 'draft';
            $draft->setPublishedAt('none' === $draftPublishedAt ? null : new \DateTime($draftPublishedAt));
            $draft->setPublishedResource($component);
            $targets[] = $this->persist($draft);
        }
        $this->entityManager->flush();
        $ids = array_map(static fn (DummyPublishableComponent $target): mixed => $target->getId(), $targets);
        $this->entityManager->clear();

        foreach ($ids as $id) {
            $target = $this->entityManager->find(DummyPublishableComponent::class, $id);
            self::assertNotNull($target);
            if ($isRefused) {
                self::assertRefused(409, 'This component is scheduled to be published', fn () => $this->publishableComponents()->assertNotScheduled($target));
                continue;
            }
            $this->publishableComponents()->assertNotScheduled($target);
        }
    }
}
