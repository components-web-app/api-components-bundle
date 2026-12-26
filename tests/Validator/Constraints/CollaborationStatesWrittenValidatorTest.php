<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Validator\Constraints;

use Cwa\ApiBundle\Model\CollaborationState\CollaborationStateWrite;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Validator\Constraints\CollaborationStatesWritten;
use Cwa\ApiBundle\Validator\Constraints\CollaborationStatesWrittenValidator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

class CollaborationStatesWrittenValidatorTest extends ConstraintValidatorTestCase
{
    private const string MESSAGE = 'A state can only be saved with a write of its field "{{ field }}".';

    private RequestStack $requestStack;

    protected function createValidator(): ConstraintValidatorInterface
    {
        $metadata = $this->createStub(ClassMetadata::class);
        $metadata->method('hasField')->willReturnCallback(static fn (string $field): bool => \in_array($field, ['html', 'uiComponent'], true));
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('getClassMetadata')->willReturn($metadata);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturnCallback(static fn (string $class): ?ObjectManager => DummyHtmlContent::class === $class ? $manager : null);
        $this->requestStack = new RequestStack();

        return new CollaborationStatesWrittenValidator($registry, $this->requestStack);
    }

    public function test_a_state_for_a_field_the_body_writes_is_valid(): void
    {
        $this->withBody(['html' => '<p>After</p>', 'collaborationStates' => []]);

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->assertNoViolation();
    }

    public function test_a_state_for_a_field_the_body_does_not_write_is_refused_at_its_key(): void
    {
        $this->withBody(['uiComponent' => 'Wide']);

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'html')->atPath('property.path[html]')->assertRaised();
    }

    public function test_a_key_the_class_does_not_map_is_refused_even_when_the_body_has_it(): void
    {
        $this->withBody(['missing' => 'x']);

        $this->validator->validate(['missing' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'missing')->atPath('property.path[missing]')->assertRaised();
    }

    public function test_each_refused_key_has_its_own_violation(): void
    {
        $this->withBody(['html' => '<p>After</p>']);

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash'), 'uiComponent' => new CollaborationStateWrite('AQID', 'hash'), 'missing' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'uiComponent')->atPath('property.path[uiComponent]')
            ->buildNextViolation(self::MESSAGE)->setParameter('{{ field }}', 'missing')->atPath('property.path[missing]')
            ->assertRaised();
    }

    public function test_without_a_request_nothing_counts_as_written(): void
    {
        $this->setObject(new DummyHtmlContent());

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'html')->atPath('property.path[html]')->assertRaised();
    }

    public function test_a_body_that_is_not_json_writes_nothing(): void
    {
        $this->setObject(new DummyHtmlContent());
        $this->requestStack->push(new Request(content: 'html=x'));

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'html')->atPath('property.path[html]')->assertRaised();
    }

    public function test_a_class_with_no_entity_manager_maps_nothing(): void
    {
        $this->setObject(new \stdClass());
        $this->requestStack->push(new Request(content: '{"html":"x"}'));

        $this->validator->validate(['html' => new CollaborationStateWrite('AQID', 'hash')], new CollaborationStatesWritten());

        $this->buildViolation(self::MESSAGE)->setParameter('{{ field }}', 'html')->atPath('property.path[html]')->assertRaised();
    }

    public function test_no_states_is_valid_with_no_request(): void
    {
        $this->setObject(new DummyHtmlContent());

        $this->validator->validate([], new CollaborationStatesWritten());

        $this->assertNoViolation();
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate([], new NotBlank());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function withBody(array $body): void
    {
        $this->setObject(new DummyHtmlContent());
        $this->requestStack->push(new Request(content: json_encode($body, \JSON_THROW_ON_ERROR)));
    }
}
