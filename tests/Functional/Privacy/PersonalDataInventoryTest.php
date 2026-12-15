<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Privacy;

use Composer\InstalledVersions;
use Doctrine\ORM\Mapping\ClassMetadata;
use Silverback\ApiComponentsBundle\DependencyInjection\McpRequirements;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\PersonalDataInventory;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;

final class PersonalDataInventoryTest extends FunctionalTestCase
{
    public function test_every_column_of_an_inventoried_class_has_an_entry_and_every_entry_a_column(): void
    {
        $metadata = self::allMetadata();
        foreach (PersonalDataInventory::ENTRIES as $class => $entries) {
            if (!self::isMcpSupported() && str_starts_with($class, 'Silverback\\ApiComponentsBundle\\Mcp\\')) {
                continue;
            }
            $concrete = self::concreteOf($class, $metadata);
            $mapped = [...$concrete->getFieldNames(), ...$concrete->getAssociationNames()];
            $declared = array_values(array_filter($mapped, static fn (string $field): bool => !is_subclass_of($concrete->getReflectionProperty($field)->getDeclaringClass()->getName(), $class)));
            sort($declared);
            $listed = array_keys($entries);
            sort($listed);

            self::assertSame([], array_values(array_diff($declared, $listed)), $class . ' has columns missing from the inventory.');
            self::assertSame([], array_values(array_diff($listed, $mapped)), $class . ' lists properties it does not map.');
        }
    }

    public function test_every_bundle_entity_holding_a_user_is_inventoried(): void
    {
        foreach (self::allMetadata() as $metadata) {
            if (!str_starts_with($metadata->getName(), 'Silverback\\ApiComponentsBundle\\') || str_starts_with($metadata->getName(), 'Silverback\\ApiComponentsBundle\\Tests\\')) {
                continue;
            }
            foreach ($metadata->getAssociationNames() as $association) {
                if (is_a($metadata->getAssociationTargetClass($association), AbstractUser::class, true)) {
                    self::assertArrayHasKey($metadata->getName(), PersonalDataInventory::ENTRIES, $metadata->getName() . ' holds a user and is not in the inventory.');
                }
            }
        }
    }

    public function test_every_bundle_column_holding_a_user_id_is_inventoried(): void
    {
        $found = [];
        foreach (self::allMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || !str_starts_with($metadata->getName(), 'Silverback\\ApiComponentsBundle\\') || str_starts_with($metadata->getName(), 'Silverback\\ApiComponentsBundle\\Tests\\')) {
                continue;
            }
            foreach ($metadata->getFieldNames() as $field) {
                if (1 === preg_match('/(?:^|_)(?:user|actor)_id\z/', $metadata->getColumnName($field))) {
                    $found[] = $metadata->getName() . '::' . $field;
                    self::assertArrayHasKey($field, PersonalDataInventory::ENTRIES[$metadata->getName()] ?? [], $metadata->getName() . '::' . $field . ' holds a user id and is not in the inventory.');
                }
            }
        }

        self::assertNotSame([], $found);
    }

    /**
     * @return list<ClassMetadata<object>>
     */
    private static function allMetadata(): array
    {
        static::bootKernel(self::isMcpSupported() ? ['bundleConfig' => ['mcp' => ['enabled' => true, 'api_origin' => 'https://example.com', 'front_end_origin' => 'https://www.example.com', 'sign_in' => ['enabled' => true]]]] : []);

        return self::getEntityManager()->getMetadataFactory()->getAllMetadata();
    }

    private static function isMcpSupported(): bool
    {
        return McpRequirements::supportsApiPlatform(class_exists(...), InstalledVersions::getVersion('api-platform/core'));
    }

    /**
     * @param class-string                $class
     * @param list<ClassMetadata<object>> $metadata
     *
     * @return ClassMetadata<object>
     */
    private static function concreteOf(string $class, array $metadata): ClassMetadata
    {
        foreach ($metadata as $candidate) {
            if (!$candidate->isMappedSuperclass && is_a($candidate->getName(), $class, true)) {
                return $candidate;
            }
        }

        self::fail($class . ' is not mapped.');
    }
}
