<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\AuditLog;

use Cwa\ApiBundle\Helper\AuditLog\AuditLogUpdatePublisher;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Security\AttemptCounter;
use Cwa\ApiBundle\Tests\Security\AttemptCounterDatabase;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Mercure\Exception\InvalidArgumentException;
use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final class AuditLogUpdatePublisherTest extends TestCase
{
    private const string TOPIC = 'https://example.com/_/audit_log_entries';

    /** @var list<Update> */
    private array $published = [];
    private TestHandler $errors;

    protected function setUp(): void
    {
        $this->errors = new TestHandler();
    }

    public function test_one_private_update_naming_nothing_is_published_however_many_times_it_is_asked(): void
    {
        $publisher = $this->publisher(AttemptCounterDatabase::inMemoryCounter());

        $publisher->publish();
        $publisher->publish();

        self::assertCount(1, $this->published);
        self::assertSame([[self::TOPIC], '{"@type":"CwaAuditLogUpdate"}', true], [$this->published[0]->getTopics(), $this->published[0]->getData(), $this->published[0]->isPrivate()]);
        self::assertSame([], $this->errors->getRecords());
    }

    public function test_nothing_is_published_or_counted_without_a_topic(): void
    {
        $counter = AttemptCounterDatabase::inMemoryCounter();

        $this->publisher($counter, topic: null)->publish();
        self::assertSame([], $this->published);

        $this->publisher($counter)->publish();
        self::assertCount(1, $this->published);
    }

    public function test_an_update_that_cannot_be_counted_is_published(): void
    {
        $entityManager = AttemptCounterDatabase::entityManager(['driver' => 'pdo_sqlite', 'memory' => true]);
        $publisher = $this->publisher(new AttemptCounter(AttemptCounterDatabase::store($entityManager), new NativeClock()));

        $publisher->publish();
        self::assertCount(1, $this->published);

        $entityManager->getConnection()->beginTransaction();
        $publisher->publish();
        self::assertCount(2, $this->published);
        self::assertSame([], $this->errors->getRecords());
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function provideFailures(): iterable
    {
        yield 'the hub refuses it' => [new RuntimeException('down')];
        yield 'the hub is not reached' => [new TransportException('down')];
        yield 'its token is not configured' => [new InvalidArgumentException('down')];
    }

    #[DataProvider('provideFailures')]
    public function test_a_failed_update_is_only_logged(\Throwable $failure): void
    {
        $this->publisher(AttemptCounterDatabase::inMemoryCounter(), $failure)->publish();

        self::assertTrue($this->errors->hasErrorThatContains('The security log update could not be published'));
        self::assertSame(['down', $failure], [$this->errors->getRecords()[0]->context['message'], $this->errors->getRecords()[0]->context['exception']]);
    }

    private function publisher(AttemptCounter $counter, ?\Throwable $failure = null, ?string $topic = self::TOPIC): AuditLogUpdatePublisher
    {
        $authorization = $this->createStub(MercureAuthorization::class);
        $authorization->method('getAuditLogTopic')->willReturn($topic);
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update) use ($failure): string {
            if (null !== $failure) {
                throw $failure;
            }
            $this->published[] = $update;

            return 'id';
        });

        return new AuditLogUpdatePublisher($authorization, $hub, $counter, new Logger('app', [$this->errors]));
    }
}
