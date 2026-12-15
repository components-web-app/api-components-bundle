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

use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Update;

final class MercureDeferredPublishTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use MercureTrait;
    use SiteTrait;

    private const string CLIENT_ID = '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b';

    public function test_a_write_makes_no_sub_request_before_its_response_and_its_reads_follow_when_the_kernel_terminates(): void
    {
        $client = static::createClient();
        $admin = self::loginAsAdmin($client);
        $layout = self::iriOf(self::createLayout('deferred'));
        HubStub::clearPublished();
        $client->disableReboot();
        $subRequests = ['response' => 0, 'terminate' => 0];
        $phase = 'response';
        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(KernelEvents::TERMINATE, static function () use (&$phase): void {
            $phase = 'terminate';
        }, 4096);
        $dispatcher->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use (&$subRequests, &$phase): void {
            if (!$event->isMainRequest()) {
                ++$subRequests[$phase];
            }
        }, 4096);

        self::requestJsonLd($client, 'PATCH', $layout, ['uiComponent' => 'Changed'], [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseIsSuccessful();
        self::assertSame(['response' => 0, 'terminate' => 1], $subRequests);
        self::assertSame([false, true], array_map(static fn (Update $update): bool => $update->isPrivate(), self::mercureUpdatesFor($layout)));
        $private = self::mercureUpdateData(self::mercureUpdateFor($layout, true));
        self::assertSame('Changed', $private['uiComponent'] ?? null);
        self::assertSame(['clientId' => self::CLIENT_ID, 'userId' => self::iriOf($admin)], array_intersect_key($private['_metadata']['lastWrite'] ?? [], ['clientId' => true, 'userId' => true]));
    }

    public function test_nothing_a_request_queued_is_published_by_a_later_request_through_the_same_kernel(): void
    {
        static::bootKernel();
        $admin = self::createUser(['ROLE_ADMIN']);
        $first = self::iriOf(self::createLayout('first'));
        $second = self::iriOf(self::createLayout('second'));
        $token = self::createToken($admin);
        $kernel = static::$kernel;
        $resetter = $kernel->getContainer()->get('services_resetter');
        HubStub::clearPublished();
        $write = static fn (string $iri): Request => Request::create($iri, 'PATCH', cookies: ['api_components' => $token], server: ['HTTP_ACCEPT' => 'application/ld+json', 'CONTENT_TYPE' => 'application/merge-patch+json'], content: '{"uiComponent":"Changed"}');
        $read = static fn (): Request => Request::create('/_/layouts', 'GET', server: ['HTTP_ACCEPT' => 'application/ld+json']);

        self::assertSame(200, $kernel->handle($write($first))->getStatusCode());
        self::assertSame([], self::mercureUpdates(), 'A write published before the kernel terminated.');
        $resetter->reset();

        $request = $read();
        $kernel->terminate($request, $kernel->handle($request));
        self::assertSame([], self::mercureUpdates(), 'A request published what an earlier request queued.');
        $resetter->reset();

        $request = $write($second);
        $kernel->terminate($request, $kernel->handle($request));
        self::assertNotSame([], self::mercureUpdatesFor($second));
        self::assertSame([], self::mercureUpdatesFor($first));
        $resetter->reset();
        HubStub::clearPublished();

        $request = $read();
        $kernel->terminate($request, $kernel->handle($request));
        self::assertSame([], self::mercureUpdates(), 'A request published what an earlier request already published.');
    }
}
