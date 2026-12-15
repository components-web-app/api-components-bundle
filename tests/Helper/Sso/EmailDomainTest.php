<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Sso\EmailDomain;

final class EmailDomainTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function addresses(): iterable
    {
        yield 'an address' => ['user@example.com', 'example.com'];
        yield 'upper case' => ['User@Example.COM', 'example.com'];
        yield 'unicode upper case' => ["user@\u{c9}XAMPLE.com", "\u{e9}xample.com"];
        yield 'a quoted at sign' => ['"a@b"@example.com', 'example.com'];
        yield 'no at sign' => ['example.com', null];
        yield 'nothing before the at sign' => ['@example.com', null];
        yield 'nothing after the at sign' => ['user@', null];
        yield 'null' => [null, null];
    }

    #[DataProvider('addresses')]
    public function test_the_domain_is_the_lower_cased_part_after_the_last_at_sign(?string $address, ?string $domain): void
    {
        self::assertSame($domain, EmailDomain::of($address));
    }

    public function test_a_domain_is_matched_whatever_its_case(): void
    {
        self::assertTrue(EmailDomain::isIn('user@Example.com', ['other.org', 'EXAMPLE.COM']));
        self::assertFalse(EmailDomain::isIn('user@sub.example.com', ['example.com']));
        self::assertFalse(EmailDomain::isIn('user@example.com', []));
        self::assertFalse(EmailDomain::isIn(null, ['example.com']));
        self::assertFalse(EmailDomain::isIn('example.com', ['example.com']));
    }
}
