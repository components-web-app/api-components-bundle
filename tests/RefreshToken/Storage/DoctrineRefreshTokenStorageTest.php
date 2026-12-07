<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\RefreshToken\Storage;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\RefreshToken\Storage\DoctrineRefreshTokenStorage;

#[CoversClass(DoctrineRefreshTokenStorage::class)]
final class DoctrineRefreshTokenStorageTest extends TestCase
{
    public function test_a_ttl_of_zero_from_the_environment_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('silverback_api_components.refresh_token.ttl must be at least 1 second, got 0.');

        new DoctrineRefreshTokenStorage($this->createStub(ManagerRegistry::class), 0, ['class' => 'App\Entity\RefreshToken']);
    }

    public function test_a_ttl_of_one_second_is_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        new DoctrineRefreshTokenStorage($this->createStub(ManagerRegistry::class), 1, ['class' => 'App\Entity\RefreshToken']);
    }
}
