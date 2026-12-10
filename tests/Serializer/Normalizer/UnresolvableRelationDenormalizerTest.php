<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer\Normalizer;

use ApiPlatform\Validator\Exception\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Exception\UnresolvableRelationException;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UnresolvableRelationDenormalizer;
use Symfony\Component\Serializer\Exception\LogicException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\TypeInfo\Type;

#[CoversClass(UnresolvableRelationDenormalizer::class)]
#[CoversClass(UnresolvableRelationException::class)]
class UnresolvableRelationDenormalizerTest extends TestCase
{
    private const string IRI = '/_/component_groups/gone';

    public static function supportedData(): iterable
    {
        $relation = ['api_denormalize' => true, 'relation_native_type' => Type::object(ComponentPosition::class), 'deserialization_path' => 'componentGroup'];
        $root = ['resource_class' => ComponentPosition::class];

        yield 'an IRI given to a relation' => [true, self::IRI, $relation];
        yield 'an IRI given to a relation it already wraps' => [false, self::IRI, $relation + ['UNRESOLVABLE_RELATION_DENORMALIZER_RELATION_CALLED' => true]];
        yield 'an IRI outside an API Platform denormalization' => [false, self::IRI, ['relation_native_type' => Type::object(ComponentPosition::class)]];
        yield 'a string that is not a relation' => [false, 'text', ['api_denormalize' => true, 'deserialization_path' => 'title']];
        yield 'a string given at the root after the root was wrapped' => [false, self::IRI, $root + ['api_denormalize' => true]];
        yield 'the body of a request' => [true, ['componentGroup' => self::IRI], $root];
        yield 'the body of a request it already wraps' => [false, ['componentGroup' => self::IRI], $root + ['UNRESOLVABLE_RELATION_DENORMALIZER_ROOT_CALLED' => true]];
        yield 'a nested document' => [false, ['componentGroup' => self::IRI], $root + ['deserialization_path' => 'componentPositions[0]']];
        yield 'a document that is not a resource' => [false, ['componentGroup' => self::IRI], []];
    }

    #[DataProvider('supportedData')]
    public function test_only_a_relation_iri_and_the_body_of_a_request_are_wrapped(bool $supported, mixed $data, array $context): void
    {
        self::assertSame($supported, (new UnresolvableRelationDenormalizer())->supportsDenormalization($data, ComponentPosition::class, 'jsonld', $context));
    }

    public function test_it_supports_every_type_without_caching_the_answer(): void
    {
        self::assertSame(['object' => false], (new UnresolvableRelationDenormalizer())->getSupportedTypes('jsonld'));
    }

    public function test_a_relation_that_resolves_is_returned_with_the_relation_marked_as_wrapped(): void
    {
        $item = new ComponentPosition();
        $inner = self::inner(static fn (mixed $data, string $type, ?string $format, array $context): object => $item);
        $denormalizer = self::denormalizer($inner);

        self::assertSame($item, $denormalizer->denormalize(self::IRI, ComponentPosition::class, 'jsonld', ['api_denormalize' => true, 'deserialization_path' => 'component']));
        self::assertSame([self::IRI, ComponentPosition::class, 'jsonld', ['api_denormalize' => true, 'deserialization_path' => 'component', 'UNRESOLVABLE_RELATION_DENORMALIZER_RELATION_CALLED' => true]], $inner->calls[0]);
    }

    public static function relationFailures(): iterable
    {
        yield 'an item that does not exist' => [new UnexpectedValueException('Item not found for "/_/component_groups/gone".')];
        yield 'an item of another class' => [NotNormalizableValueException::createForUnexpectedDataType('Invalid IRI "/_/component_groups/gone".', self::IRI, [ComponentPosition::class], 'componentGroup', true)];
    }

    #[DataProvider('relationFailures')]
    public function test_a_relation_that_does_not_resolve_is_an_unresolvable_relation_at_its_path(UnexpectedValueException $failure): void
    {
        $denormalizer = self::denormalizer(self::inner(static fn () => throw $failure));

        try {
            $denormalizer->denormalize(self::IRI, ComponentPosition::class, 'jsonld', ['api_denormalize' => true, 'deserialization_path' => 'componentGroup']);
            self::fail('No exception was thrown.');
        } catch (UnresolvableRelationException $exception) {
            self::assertSame('componentGroup', $exception->getPath());
            self::assertSame($failure, $exception->getPrevious());
            self::assertSame('The item "/_/component_groups/gone" does not exist.', $exception->getMessage());
            self::assertSame(['string'], $exception->getExpectedTypes());
            self::assertSame('string', $exception->getCurrentType());
            self::assertTrue($exception->canUseMessageForUser());
            self::assertSame(0, $exception->getCode());
        }
    }

    public function test_a_relation_with_no_path_is_an_unresolvable_relation_at_the_root(): void
    {
        $denormalizer = self::denormalizer(self::inner(static fn () => throw new UnexpectedValueException('Invalid IRI.')));

        try {
            $denormalizer->denormalize(self::IRI, ComponentPosition::class, 'jsonld', ['api_denormalize' => true]);
            self::fail('No exception was thrown.');
        } catch (UnresolvableRelationException $exception) {
            self::assertNull($exception->getPath());
            self::assertSame('', $exception->toViolation()->getPropertyPath());
        }
    }

    public function test_any_other_failure_of_a_relation_is_left_alone(): void
    {
        $failure = new LogicException('The injected serializer must be a denormalizer.');
        $denormalizer = self::denormalizer(self::inner(static fn () => throw $failure));

        $this->expectExceptionObject($failure);

        $denormalizer->denormalize(self::IRI, ComponentPosition::class, 'jsonld', ['api_denormalize' => true, 'deserialization_path' => 'componentGroup']);
    }

    public function test_the_body_of_a_request_is_returned_with_the_root_marked_as_wrapped(): void
    {
        $position = new ComponentPosition();
        $inner = self::inner(static fn (): object => $position);
        $denormalizer = self::denormalizer($inner);

        self::assertSame($position, $denormalizer->denormalize(['sortValue' => 1], ComponentPosition::class, 'jsonld', ['resource_class' => ComponentPosition::class]));
        self::assertSame([['sortValue' => 1], ComponentPosition::class, 'jsonld', ['resource_class' => ComponentPosition::class, 'UNRESOLVABLE_RELATION_DENORMALIZER_ROOT_CALLED' => true]], $inner->calls[0]);
    }

    public function test_an_unresolvable_relation_in_the_body_of_a_request_is_one_violation_at_its_path(): void
    {
        $previous = new UnexpectedValueException('Item not found.');
        $denormalizer = self::denormalizer(self::inner(static fn () => throw new UnresolvableRelationException(self::IRI, 'componentGroup', $previous)));

        try {
            $denormalizer->denormalize(['componentGroup' => self::IRI], ComponentPosition::class, 'jsonld', ['resource_class' => ComponentPosition::class]);
            self::fail('No exception was thrown.');
        } catch (ValidationException $exception) {
            self::assertSame([['componentGroup', 'The item "/_/component_groups/gone" does not exist.', 'The item "{{ iri }}" does not exist.', ['{{ iri }}' => self::IRI], self::IRI, UnresolvableRelationException::CODE, null]], self::violations($exception));
        }
    }

    public function test_any_other_failure_of_the_body_of_a_request_is_left_alone(): void
    {
        $failure = NotNormalizableValueException::createForUnexpectedDataType('The type of the "sortValue" attribute must be "int".', 'one', ['int'], 'sortValue', true);
        $denormalizer = self::denormalizer(self::inner(static fn () => throw $failure));

        $this->expectExceptionObject($failure);

        $denormalizer->denormalize(['sortValue' => 'one'], ComponentPosition::class, 'jsonld', ['resource_class' => ComponentPosition::class]);
    }

    public function test_collected_unresolvable_relations_are_one_violation_each_without_the_other_collected_errors(): void
    {
        $errors = [];
        $context = ['resource_class' => ComponentPosition::class];
        $context['not_normalizable_value_exceptions'] = &$errors;
        $denormalizer = self::denormalizer(self::inner(static function (mixed $data, string $type, ?string $format, array $context): object {
            $context['not_normalizable_value_exceptions'][] = new UnresolvableRelationException('/component/gone', 'component');
            $context['not_normalizable_value_exceptions'][] = NotNormalizableValueException::createForUnexpectedDataType('Not an int.', 'one', ['int'], 'sortValue', true);
            $context['not_normalizable_value_exceptions'][] = new UnresolvableRelationException(self::IRI, 'componentGroup');

            return new ComponentPosition();
        }));

        try {
            $denormalizer->denormalize(['component' => '/component/gone', 'componentGroup' => self::IRI, 'sortValue' => 'one'], ComponentPosition::class, 'jsonld', $context);
            self::fail('No exception was thrown.');
        } catch (ValidationException $exception) {
            self::assertSame([
                ['component', 'The item "/component/gone" does not exist.', 'The item "{{ iri }}" does not exist.', ['{{ iri }}' => '/component/gone'], '/component/gone', UnresolvableRelationException::CODE, null],
                ['componentGroup', 'The item "/_/component_groups/gone" does not exist.', 'The item "{{ iri }}" does not exist.', ['{{ iri }}' => self::IRI], self::IRI, UnresolvableRelationException::CODE, null],
            ], self::violations($exception));
        }
    }

    public function test_collected_errors_with_no_unresolvable_relation_are_left_to_the_serializer(): void
    {
        $errors = [];
        $context = ['resource_class' => ComponentPosition::class];
        $context['not_normalizable_value_exceptions'] = &$errors;
        $position = new ComponentPosition();
        $denormalizer = self::denormalizer(self::inner(static function (mixed $data, string $type, ?string $format, array $context) use ($position): object {
            $context['not_normalizable_value_exceptions'][] = NotNormalizableValueException::createForUnexpectedDataType('Not an int.', 'one', ['int'], 'sortValue', true);

            return $position;
        }));

        self::assertSame($position, $denormalizer->denormalize(['sortValue' => 'one'], ComponentPosition::class, 'jsonld', $context));
        self::assertCount(1, $errors);
    }

    public function test_the_violation_code_is_a_stable_uuid(): void
    {
        self::assertSame('5c2e9a7d-3f1b-4e86-a0d4-8b7c6e1f2a93', UnresolvableRelationException::CODE);
    }

    private static function denormalizer(DenormalizerInterface $inner): UnresolvableRelationDenormalizer
    {
        $denormalizer = new UnresolvableRelationDenormalizer();
        $denormalizer->setDenormalizer($inner);

        return $denormalizer;
    }

    /**
     * @return list<array{string, string, string, array<string, string>, mixed, ?string, mixed}>
     */
    private static function violations(ValidationException $exception): array
    {
        $violations = [];
        foreach ($exception->getConstraintViolationList() as $violation) {
            $violations[] = [$violation->getPropertyPath(), $violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $violation->getInvalidValue(), $violation->getCode(), $violation->getRoot()];
        }

        return $violations;
    }

    private static function inner(\Closure $answer): DenormalizerInterface
    {
        return new class($answer) implements DenormalizerInterface {
            /** @var list<array{mixed, string, ?string, array<string, mixed>}> */
            public array $calls = [];

            public function __construct(private readonly \Closure $answer)
            {
            }

            public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
            {
                $this->calls[] = [$data, $type, $format, $context];

                return ($this->answer)($data, $type, $format, $context);
            }

            public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => false];
            }
        };
    }
}
