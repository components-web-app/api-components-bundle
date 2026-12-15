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

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\CollaborationState;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\NestedWriteDenormalizer;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;

#[CoversClass(NestedWriteDenormalizer::class)]
class NestedWriteDenormalizerTest extends TestCase
{
    private const array NESTED = ['api_denormalize' => true];

    public static function guardedClasses(): iterable
    {
        foreach ([AbstractComponent::class, Form::class, Page::class, AbstractPageData::class, AbstractUser::class, CollaborationState::class, ComponentGroup::class, ComponentPosition::class, Layout::class, Route::class, SiteConfigParameter::class] as $class) {
            yield $class => [$class];
        }
    }

    #[DataProvider('guardedClasses')]
    public function test_a_nested_document_naming_an_existing_resource_is_taken(string $class): void
    {
        self::assertTrue((new NestedWriteDenormalizer())->supportsDenormalization(['@id' => '/existing'], $class, 'jsonld', self::NESTED));
    }

    public static function documents(): iterable
    {
        $route = new Route();

        yield 'an @id in JSON-LD' => [true, ['@id' => '/existing'], 'jsonld', self::NESTED];
        yield 'an @id in JSON' => [true, ['@id' => '/existing'], 'json', self::NESTED];
        yield 'an id in JSON' => [true, ['id' => 'existing'], 'json', self::NESTED];
        yield 'an id in JSON-LD, which names nothing' => [false, ['id' => 'existing'], 'jsonld', self::NESTED];
        yield 'no identifier, over the linked resource' => [true, ['path' => '/new'], 'json', self::NESTED + ['object_to_populate' => $route]];
        yield 'no identifier, inside a collection' => [false, ['path' => '/new'], 'json', self::NESTED + ['object_to_populate' => new \ArrayObject()]];
        yield 'a new resource' => [false, ['path' => '/new'], 'json', self::NESTED];
        yield 'a new resource with a null @id' => [false, ['@id' => null, 'path' => '/new'], 'jsonld', self::NESTED];
        yield 'an IRI' => [false, '/existing', 'jsonld', self::NESTED + ['object_to_populate' => $route]];
        yield 'the body of the request itself' => [false, ['@id' => '/existing'], 'jsonld', ['object_to_populate' => $route]];
    }

    #[DataProvider('documents')]
    public function test_only_a_nested_update_of_an_existing_resource_is_taken(bool $taken, array|string $data, string $format, array $context): void
    {
        self::assertSame($taken, (new NestedWriteDenormalizer())->supportsDenormalization($data, Route::class, $format, $context));
    }

    public static function userDocuments(): iterable
    {
        foreach (['jsonld', 'json', 'multipart'] as $format) {
            yield "a new user in $format" => [true, ['username' => 'new'], $format, self::NESTED];
            yield "an existing user in $format" => [true, ['@id' => '/existing'], $format, self::NESTED];
            yield "an empty document in $format" => [true, [], $format, self::NESTED];
            yield "an IRI in $format, which writes nothing to the user" => [false, '/existing', $format, self::NESTED];
            yield "the body of the users endpoint itself in $format" => [false, ['@id' => '/existing', 'username' => 'new'], $format, []];
        }
    }

    #[DataProvider('userDocuments')]
    public function test_every_nested_document_for_a_user_is_taken_because_only_the_users_endpoint_checks_one(bool $taken, array|string $data, string $format, array $context): void
    {
        self::assertSame($taken, (new NestedWriteDenormalizer())->supportsDenormalization($data, AbstractUser::class, $format, $context));
    }

    public function test_a_nested_user_is_refused_as_neither_created_nor_updated(): void
    {
        $this->expectException(NotNormalizableValueException::class);
        $this->expectExceptionMessage('A "AbstractUser" cannot be created or updated by a nested document. Use IRIs instead.');

        (new NestedWriteDenormalizer())->denormalize(['username' => 'new'], AbstractUser::class, 'jsonld', self::NESTED);
    }

    public function test_an_application_resource_is_left_alone(): void
    {
        self::assertFalse((new NestedWriteDenormalizer())->supportsDenormalization(['@id' => '/existing'], \stdClass::class, 'jsonld', self::NESTED));
    }

    public function test_a_nested_update_is_refused_with_its_path(): void
    {
        try {
            (new NestedWriteDenormalizer())->denormalize(['@id' => '/existing'], Route::class, 'jsonld', self::NESTED + ['deserialization_path' => 'route']);
        } catch (NotNormalizableValueException $exception) {
            self::assertSame('An existing "Route" cannot be updated by a nested document. Use IRIs instead.', $exception->getMessage());
            self::assertSame(['string'], $exception->getExpectedTypes());
            self::assertSame('array', $exception->getCurrentType());
            self::assertSame('route', $exception->getPath());
            self::assertTrue($exception->canUseMessageForUser());

            return;
        }
        self::fail('The nested update was not refused.');
    }

    public function test_the_decision_is_never_cached(): void
    {
        self::assertSame([
            AbstractUser::class => false,
            AbstractComponent::class => false,
            AbstractPage::class => false,
            CollaborationState::class => false,
            ComponentGroup::class => false,
            ComponentPosition::class => false,
            Layout::class => false,
            Route::class => false,
            SiteConfigParameter::class => false,
        ], (new NestedWriteDenormalizer())->getSupportedTypes('jsonld'));
    }
}
