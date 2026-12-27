<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Cwa\ApiBundle\DataProcessor\StateProcessor\CollaborationStateWriteStateProcessor;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Exception\ResourceVersionConflictException;
use Cwa\ApiBundle\Model\CollaborationState\CollaborationStateWrite;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use Cwa\ApiBundle\Tests\Helper\Publishable\PublishableDatabaseTrait;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Validator\ConstraintViolationInterface;

final class CollaborationStateWriteStateProcessorTest extends TestCase
{
    use PublishableDatabaseTrait;

    private int $innerCalls = 0;

    protected function setUp(): void
    {
        $this->setUpPublishableDatabase();
    }

    public function test_data_that_is_not_content_goes_straight_to_the_write(): void
    {
        $data = new \stdClass();

        self::assertSame($data, $this->processor()->process($data, new Patch()));
        self::assertSame(1, $this->innerCalls);
    }

    public function test_content_without_states_is_written_with_no_state(): void
    {
        $component = $this->storedComponent();

        self::assertSame($component, $this->processor()->process($component, new Patch()));
        self::assertSame(1, $this->innerCalls);
        self::assertSame([], $this->storedStates());
    }

    public function test_states_with_no_entity_manager_for_them_are_refused_before_anything_is_written(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);
        $component = $this->storedComponent();
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('AQID', 'after')]);

        try {
            $this->processor(registry: $registry)->process($component, new Patch());
            self::fail('No exception was thrown.');
        } catch (\LogicException $exception) {
            self::assertSame('CollaborationState has no entity manager.', $exception->getMessage());
        }

        self::assertSame(0, $this->innerCalls);
        self::assertSame([], $this->storedStates());
    }

    public function test_a_new_state_is_saved_in_the_same_flush_as_the_component(): void
    {
        $component = $this->storedComponent();
        $component->html = '<p>After</p>';
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('AQID', 'after')]);

        $this->processor()->process($component, new Patch());

        $states = $this->storedStates();
        self::assertCount(1, $states);
        self::assertSame($component, $states[0]->getComponent());
        self::assertNull($states[0]->getPageData());
        self::assertSame('html', $states[0]->getField());
        self::assertSame('AQID', $states[0]->getState());
        self::assertSame('after', $states[0]->getHtmlHash());
        self::assertSame(1, $this->innerCalls);
    }

    public function test_the_states_are_cleared_from_the_component_once_taken(): void
    {
        $component = $this->storedComponent();
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('AQID', 'after')]);

        $this->processor()->process($component, new Patch());

        self::assertSame([], $component->collaborationStatesToWrite());
    }

    public function test_a_state_whose_version_matches_is_replaced(): void
    {
        $component = $this->storedComponent();
        $stored = $this->storedState($component, 'html');
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('BBBB', 'after', 1)]);

        $this->processor()->process($component, new Patch());

        $states = $this->storedStates();
        self::assertCount(1, $states);
        self::assertSame($stored, $states[0]);
        self::assertSame('BBBB', $stored->getState());
        self::assertSame('after', $stored->getHtmlHash());
        self::assertSame('html', $stored->getField());
    }

    public function test_a_state_of_another_field_is_left_alone(): void
    {
        $component = $this->storedComponent();
        $other = $this->storedState($component, 'uiComponent');
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('BBBB', 'after')]);

        $this->processor()->process($component, new Patch());

        self::assertCount(2, $this->storedStates());
        self::assertSame('AQID', $other->getState());
    }

    public function test_a_stale_state_version_is_a_conflict_before_anything_is_written(): void
    {
        $this->assertConflict(1, 2);
    }

    public function test_a_new_state_where_one_exists_is_a_conflict(): void
    {
        $this->assertConflict(1, null);
    }

    public function test_a_version_for_a_state_that_does_not_exist_is_a_conflict(): void
    {
        $this->assertConflict(null, 1);
    }

    public function test_a_component_not_stored_yet_gets_a_new_state(): void
    {
        $component = new DummyHtmlContent();
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('AQID', 'new')]);

        $this->processor(persist: true)->process($component, new Patch());

        $states = $this->storedStates();
        self::assertCount(1, $states);
        self::assertSame($component, $states[0]->getComponent());
    }

    public function test_a_component_scheduled_for_insert_gets_a_new_state(): void
    {
        $component = new DummyHtmlContent();
        $this->entityManager->persist($component);
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('AQID', 'new')]);

        $this->processor()->process($component, new Patch());

        self::assertCount(1, $this->storedStates());
    }

    public function test_page_data_gets_a_state_of_its_own(): void
    {
        $pageData = new PageData();
        $pageData->setCollaborationStates(['title' => new CollaborationStateWrite('AQID', 'title')]);

        $this->processor(flush: false)->process($pageData, new Patch());

        $scheduled = array_values(array_filter($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions(), static fn (object $entity): bool => $entity instanceof CollaborationState));
        self::assertCount(1, $scheduled);
        self::assertSame($pageData, $scheduled[0]->getPageData());
        self::assertNull($scheduled[0]->getComponent());
        self::assertSame('title', $scheduled[0]->getField());
    }

    public function test_a_state_create_that_loses_a_race_for_its_component_field_is_a_violation_at_component(): void
    {
        $component = $this->storedComponent();
        $state = (new CollaborationState())->setComponent($component)->setField('html')->setState('MINE')->setHtmlHash('mine')->setForVersion(1);

        $violation = $this->raceViolation($state, 'component', (string) $component->getId(), 'html');

        self::assertSame(['component', CollaborationState::COMPONENT_FIELD_TAKEN, CollaborationState::COMPONENT_FIELD_TAKEN, $state, $component], [$violation->getPropertyPath(), $violation->getMessage(), $violation->getMessageTemplate(), $violation->getRoot(), $violation->getInvalidValue()]);
    }

    public function test_a_state_create_that_loses_a_race_for_its_page_data_field_is_a_violation_at_page_data(): void
    {
        $pageData = $this->entityManager->getReference(PageData::class, Uuid::uuid4());
        $state = (new CollaborationState())->setPageData($pageData)->setField('title')->setState('MINE')->setHtmlHash('mine')->setForVersion(1);

        $violation = $this->raceViolation($state, 'pageData', (string) $pageData->getId(), 'title');

        self::assertSame(['pageData', CollaborationState::PAGE_DATA_FIELD_TAKEN, $pageData], [$violation->getPropertyPath(), $violation->getMessage(), $violation->getInvalidValue()]);
    }

    public function test_a_unique_violation_while_updating_a_stored_state_is_left_as_it_is(): void
    {
        $state = $this->storedState($this->storedComponent(), 'html');
        $violation = self::uniqueViolation();

        $this->expectExceptionObject($violation);

        $this->throwingProcessor($violation)->process($state, new Patch());
    }

    public function test_a_unique_violation_for_a_state_with_no_entity_manager_is_left_as_it_is(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn(null);
        $violation = self::uniqueViolation();

        $this->expectExceptionObject($violation);

        $this->throwingProcessor($violation, $registry)->process(new CollaborationState(), new Patch());
    }

    public function test_a_new_embedded_state_that_loses_a_race_is_a_conflict(): void
    {
        $component = $this->storedComponent();
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('MINE', 'mine')]);
        $violation = self::uniqueViolation();

        try {
            $this->throwingProcessor($violation)->process($component, new Patch());
            self::fail('No conflict was thrown.');
        } catch (ResourceVersionConflictException $exception) {
            self::assertSame($violation, $exception->getPrevious());
        }
    }

    public function test_a_unique_violation_of_content_written_with_no_state_is_left_as_it_is(): void
    {
        $violation = self::uniqueViolation();

        $this->expectExceptionObject($violation);

        $this->throwingProcessor($violation)->process($this->storedComponent(), new Patch());
    }

    private function raceViolation(CollaborationState $state, string $association, string $resourceId, string $field): ConstraintViolationInterface
    {
        $connection = $this->entityManager->getConnection();
        $metadata = $this->entityManager->getClassMetadata(CollaborationState::class);
        $row = [$metadata->getColumnName('id') => (string) Uuid::uuid4(), $metadata->getSingleAssociationJoinColumnName($association) => $resourceId, $metadata->getColumnName('field') => $field, $metadata->getColumnName('state') => 'THEIRS', $metadata->getColumnName('htmlHash') => 'theirs', $metadata->getColumnName('forVersion') => 1, $metadata->getColumnName('resourceVersion') => 1];
        $table = $metadata->getTableName();
        $inner = new class(function () use ($connection, $table, $row, $state): CollaborationState {
            $connection->insert($table, $row);
            $this->entityManager->persist($state);
            $this->entityManager->flush();

            return $state;
        }) implements ProcessorInterface {
            public function __construct(private \Closure $write)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                return ($this->write)();
            }
        };

        try {
            (new CollaborationStateWriteStateProcessor($inner, $this->registry))->process($state, new Post());
            self::fail('No violation was thrown.');
        } catch (ValidationException $exception) {
            self::assertInstanceOf(UniqueConstraintViolationException::class, $exception->getPrevious());
            $violations = $exception->getConstraintViolationList();
            self::assertCount(1, $violations);

            return $violations[0];
        }
    }

    private function throwingProcessor(\Throwable $exception, ?ManagerRegistry $registry = null): CollaborationStateWriteStateProcessor
    {
        $inner = new class($exception) implements ProcessorInterface {
            public function __construct(private \Throwable $exception)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                throw $this->exception;
            }
        };

        return new CollaborationStateWriteStateProcessor($inner, $registry ?? $this->registry);
    }

    private static function uniqueViolation(): UniqueConstraintViolationException
    {
        return new UniqueConstraintViolationException(new class('duplicate') extends AbstractException {
        }, null);
    }

    private function assertConflict(?int $storedVersion, ?int $sentVersion): void
    {
        $component = $this->storedComponent();
        if (null !== $storedVersion) {
            $this->storedState($component, 'html');
        }
        $component->setCollaborationStates(['html' => new CollaborationStateWrite('MINE', 'mine', $sentVersion)]);

        try {
            $this->processor()->process($component, new Patch());
            self::fail('No conflict was thrown.');
        } catch (ResourceVersionConflictException) {
        }

        self::assertSame(0, $this->innerCalls);
        $this->entityManager->clear();
        $states = $this->entityManager->getRepository(CollaborationState::class)->findAll();
        self::assertSame(null === $storedVersion ? [] : ['AQID'], array_map(static fn (CollaborationState $state): ?string => $state->getState(), $states));
    }

    private function storedComponent(): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        $this->entityManager->persist($component);
        $this->entityManager->flush();

        return $component;
    }

    private function storedState(DummyHtmlContent $component, string $field): CollaborationState
    {
        $state = (new CollaborationState())->setComponent($component)->setField($field)->setState('AQID')->setHtmlHash('hash')->setForVersion(1);
        $this->entityManager->persist($state);
        $this->entityManager->flush();

        return $state;
    }

    /**
     * @return list<CollaborationState>
     */
    private function storedStates(): array
    {
        return $this->entityManager->getRepository(CollaborationState::class)->findAll();
    }

    private function processor(bool $flush = true, bool $persist = false, ?ManagerRegistry $registry = null): CollaborationStateWriteStateProcessor
    {
        $inner = new class($this, $flush, $persist) implements ProcessorInterface {
            public function __construct(private CollaborationStateWriteStateProcessorTest $test, private bool $flush, private bool $persist)
            {
            }

            public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
            {
                return $this->test->write($data, $this->flush, $this->persist);
            }
        };

        return new CollaborationStateWriteStateProcessor($inner, $registry ?? $this->registry);
    }

    public function write(mixed $data, bool $flush, bool $persist): mixed
    {
        ++$this->innerCalls;
        if ($persist && \is_object($data)) {
            $this->entityManager->persist($data);
        }
        if ($flush) {
            $this->entityManager->flush();
        }

        return $data;
    }
}
