<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeAuthors;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use PHPUnit\Framework\TestCase;

final class ChangeAuthorsTest extends TestCase
{
    private const string ID = '4a5c4c0e-8a39-4f3c-9d5b-0f3a5c2f7f10';

    public function test_an_author_is_their_iri_and_name_and_a_change_by_no_one_has_none(): void
    {
        $repository = $this->createMock(ChangeHistoryEntryRepository::class);
        $repository->expects(self::once())->method('authorsOf')->with('bin', ['/a', '/b', '/c', '/d'])->willReturn([
            ['iri' => '/a', 'user' => self::ID, 'username' => 'jane'],
            ['iri' => '/b', 'user' => null, 'username' => 'deleted'],
            ['iri' => '/c', 'user' => null, 'username' => null],
            ['iri' => '/d', 'user' => 'not-a-uuid', 'username' => null],
        ]);
        $iriConverter = $this->createMock(IriConverterInterface::class);
        $iriConverter->expects(self::once())->method('getIriFromResource')->with(User::class, UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => self::ID]])->willReturn('/users/jane');

        self::assertSame([
            '/a' => ['@id' => '/users/jane', 'username' => 'jane'],
            '/b' => ['@id' => null, 'username' => 'deleted'],
            '/d' => ['@id' => null, 'username' => null],
        ], new ChangeAuthors($repository, $iriConverter, User::class)->latest('bin', ['/a', '/b', '/c', '/d']));
    }

    public function test_a_user_with_no_iri_keeps_their_name_and_no_iris_ask_nothing(): void
    {
        $repository = $this->createMock(ChangeHistoryEntryRepository::class);
        $repository->expects(self::once())->method('authorsOf')->willReturn([['iri' => '/a', 'user' => self::ID, 'username' => 'jane']]);
        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willThrowException(new InvalidArgumentException());
        $authors = new ChangeAuthors($repository, $iriConverter, User::class);

        self::assertSame(['/a' => ['@id' => null, 'username' => 'jane']], $authors->latest('bin', ['/a']));
        self::assertSame([], $authors->latest('bin', []));
    }
}
