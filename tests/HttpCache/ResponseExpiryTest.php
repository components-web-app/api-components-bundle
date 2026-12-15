<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\HttpCache;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\HttpCache\ResponseExpiry;
use Silverback\ApiComponentsBundle\Mercure\AnonymousResourceReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ResponseExpiryTest extends TestCase
{
    public function test_nothing_is_recorded_until_a_moment_is(): void
    {
        $expiry = new ResponseExpiry(new RequestStack());
        $expiry->record(null);

        self::assertNull($expiry->getExpiry());
    }

    public function test_the_earliest_moment_recorded_wins(): void
    {
        $expiry = new ResponseExpiry(new RequestStack());
        $later = new \DateTimeImmutable('2999-06-01T00:00:00+00:00');
        $sooner = new \DateTimeImmutable('2999-01-01T00:00:00+00:00');

        $expiry->record($later);
        self::assertSame($later, $expiry->getExpiry());

        $expiry->record($sooner);
        $expiry->record($later);
        $expiry->record(null);
        self::assertSame($sooner, $expiry->getExpiry());
    }

    public function test_a_moment_recorded_while_reading_anonymously_for_mercure_is_ignored(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push(new Request());
        $anonymousRead = new Request();
        $anonymousRead->attributes->set(AnonymousResourceReader::REQUEST_ATTRIBUTE, true);
        $requestStack->push($anonymousRead);
        $expiry = new ResponseExpiry($requestStack);

        $expiry->record(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));
        self::assertNull($expiry->getExpiry());

        $requestStack->pop();
        $moment = new \DateTimeImmutable('2999-06-01T00:00:00+00:00');
        $expiry->record($moment);
        self::assertSame($moment, $expiry->getExpiry());
    }

    public function test_reset_forgets_the_recorded_moment(): void
    {
        $expiry = new ResponseExpiry(new RequestStack());
        $expiry->record(new \DateTimeImmutable('2999-01-01T00:00:00+00:00'));

        $expiry->reset();

        self::assertNull($expiry->getExpiry());
    }
}
