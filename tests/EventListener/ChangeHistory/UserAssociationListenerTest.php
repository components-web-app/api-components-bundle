<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\ChangeHistory;

use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\EventListener\ChangeHistory\UserAssociationListener;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;

final class UserAssociationListenerTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_the_entry_points_at_the_applications_user_class_and_keeps_its_join_column(): void
    {
        $metadata = $this->entityManager->getClassMetadata(ChangeHistoryEntry::class);
        $mapping = $metadata->getAssociationMapping('user');

        self::assertSame(User::class, $mapping->targetEntity);
        self::assertSame(['user_id', 'SET NULL', true], [$mapping->joinColumns[0]->name, $mapping->joinColumns[0]->onDelete, $mapping->joinColumns[0]->nullable]);
    }

    public function test_any_other_class_is_left_alone(): void
    {
        $metadata = new ClassMetadata(Layout::class);
        $metadata->mapManyToOne(['fieldName' => 'user', 'targetEntity' => AbstractUser::class]);

        new UserAssociationListener(User::class)->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $this->entityManager));

        self::assertSame(AbstractUser::class, $metadata->getAssociationMapping('user')->targetEntity);
    }
}
