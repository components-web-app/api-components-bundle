<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\EventListener\Doctrine;

use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\EventListener\Doctrine\CollaborationStateVersionListener;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CollaborationStateVersionListener::class)]
final class CollaborationStateVersionListenerTest extends TestCase
{
    use PublishableDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
        $this->entityManager->getEventManager()->addEventListener(Events::onFlush, new CollaborationStateVersionListener());
    }

    public function test_a_state_saved_with_a_change_to_its_component_records_the_next_version(): void
    {
        $component = $this->storedComponent();
        $component->html = '<p>After</p>';
        $state = $this->newState($component);

        $this->entityManager->flush();

        self::assertSame(2, $component->getResourceVersion());
        self::assertSame(2, $state->getForVersion());
        self::assertSame(2, $this->storedForVersion($state));
    }

    public function test_a_state_saved_with_its_new_component_records_version_one(): void
    {
        $component = new DummyHtmlContent();
        (new \ReflectionProperty(\Cwa\ApiBundle\Entity\Core\AbstractComponent::class, 'resourceVersion'))->setValue($component, 7);
        $this->entityManager->persist($component);
        $state = $this->newState($component);

        $this->entityManager->flush();

        self::assertSame(1, $state->getForVersion());
        self::assertSame(1, $this->storedForVersion($state));
    }

    public function test_a_state_saved_without_a_change_to_its_component_keeps_the_version_it_was_given(): void
    {
        $component = $this->storedComponent();
        $component->html = '<p>After</p>';
        $this->entityManager->flush();
        $state = $this->newState($component, false);
        $state->setForVersion(1);

        $this->entityManager->flush();

        self::assertSame(1, $state->getForVersion());
        self::assertSame(1, $this->storedForVersion($state));
    }

    public function test_a_changed_state_alone_keeps_its_stored_version(): void
    {
        $component = $this->storedComponent();
        $state = $this->newState($component, false);
        $state->setForVersion(1);
        $this->entityManager->flush();
        $component->html = '<p>After</p>';
        $this->entityManager->flush();

        $state->setState('BBBB');
        $this->entityManager->flush();

        self::assertSame(1, $state->getForVersion());
        self::assertSame(1, $this->storedForVersion($state));
    }

    public function test_a_changed_state_records_the_version_its_component_reaches(): void
    {
        $component = $this->storedComponent();
        $state = $this->newState($component);
        $this->entityManager->flush();

        $component->html = '<p>After</p>';
        $state->setState('BBBB');
        $this->entityManager->flush();

        self::assertSame(2, $state->getForVersion());
        self::assertSame(2, $this->storedForVersion($state));
    }

    public function test_a_state_already_at_the_right_version_is_not_written_again(): void
    {
        $component = $this->storedComponent();
        $state = $this->newState($component);
        $this->entityManager->flush();
        $state->setState('BBBB');

        $this->entityManager->flush();

        self::assertSame(1, $state->getForVersion());
        self::assertSame(2, $state->getResourceVersion());
    }

    public function test_a_state_with_no_component_or_page_data_is_left_alone(): void
    {
        $state = (new CollaborationState())->setField('html')->setState('AQID')->setHtmlHash('hash')->setForVersion(4)->markSavedWithContent();
        $this->entityManager->persist($state);

        $this->entityManager->getEventManager()->dispatchEvent(Events::onFlush, new \Doctrine\ORM\Event\OnFlushEventArgs($this->entityManager));

        self::assertSame(4, $state->getForVersion());
    }

    private function storedComponent(): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        $this->entityManager->persist($component);
        $this->entityManager->flush();

        return $component;
    }

    private function newState(DummyHtmlContent $component, bool $withContent = true): CollaborationState
    {
        $state = (new CollaborationState())->setComponent($component)->setField('html')->setState('AQID')->setHtmlHash('hash');
        if ($withContent) {
            $state->markSavedWithContent();
        }
        $this->entityManager->persist($state);

        return $state;
    }

    private function storedForVersion(CollaborationState $state): ?int
    {
        $metadata = $this->entityManager->getClassMetadata(CollaborationState::class);
        $value = $this->entityManager->getConnection()->fetchOne(\sprintf('SELECT %s FROM %s WHERE %s = ?', $metadata->getColumnName('forVersion'), $metadata->getTableName(), $metadata->getColumnName('id')), [(string) $state->getId()]);

        return false === $value || null === $value ? null : (int) $value;
    }
}
