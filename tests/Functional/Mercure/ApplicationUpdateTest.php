<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mercure;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final class ApplicationUpdateTest extends FunctionalTestCase
{
    use MercureTrait;
    use PublishableTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataThatNamesNoResourceOfThisApi(): iterable
    {
        yield 'a Turbo stream' => ['<turbo-stream action="append" target="messages"></turbo-stream>'];
        yield 'plain text' => ['deployed'];
        yield 'an IRI of another site' => ['{"@id": "https://schema.org/Thing/1", "name": "Thing"}'];
        yield 'a route that is not an API resource' => ['{"@id": "/_/health", "name": "Health"}'];
        yield 'a collection that is not publishable' => ['{"@id": "/_/layouts", "member": []}'];
    }

    #[DataProvider('dataThatNamesNoResourceOfThisApi')]
    public function test_an_applications_own_update_is_published_unchanged(string $data): void
    {
        static::bootKernel();

        self::publish($data);

        self::assertCount(1, self::mercureUpdates());
        self::assertFalse(self::mercureUpdates()[0]->isPrivate());
        self::assertSame($data, self::mercureUpdates()[0]->getData());
    }

    public function test_an_applications_update_of_a_draft_is_private_outside_a_request(): void
    {
        static::bootKernel();

        self::publishDraft();

        self::assertTrue(self::mercureUpdates()[0]->isPrivate());
    }

    public function test_an_applications_update_of_a_draft_is_private_in_the_request_of_a_caller_who_cannot_read_it(): void
    {
        static::bootKernel();

        self::publishDraft(Request::create('/'));

        self::assertTrue(self::mercureUpdates()[0]->isPrivate());
    }

    public function test_an_applications_update_of_a_published_component_stays_public_in_the_request_of_an_anonymous_caller(): void
    {
        static::bootKernel();
        $iri = self::iriOf(self::createPublishable(new \DateTimeImmutable('-1 day')));
        HubStub::clearPublished();

        self::publish(json_encode(['@id' => $iri, 'reference' => 'is_published']), Request::create('/'));

        self::assertFalse(self::mercureUpdates()[0]->isPrivate());
    }

    private static function publishDraft(?Request $request = null): void
    {
        $iri = self::iriOf(self::createPublishable());
        HubStub::clearPublished();

        self::publish(json_encode(['@id' => $iri, 'reference' => 'is_draft']), $request);
    }

    private static function publish(string $data, ?Request $request = null): void
    {
        if (null !== $request) {
            static::getContainer()->get('request_stack')->push($request);
        }
        static::getContainer()->get(HubInterface::class)->publish(new Update('https://example.com/updates', $data));
    }
}
