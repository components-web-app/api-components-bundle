<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Serializer\MappingLoader\CwaResourceLoader;

final class CwaGroups
{
    /**
     * @param class-string $class
     * @param list<string> $reachableRoles
     *
     * @return list<string>
     */
    public static function for(string $class, bool $isRead, array $reachableRoles): array
    {
        $rw = $isRead ? 'read' : 'write';
        $roles = array_map(strtolower(...), $reachableRoles);
        if (ComponentPosition::class === $class) {
            return ['ComponentPosition:' . $rw, ...array_map(static fn (string $role): string => \sprintf('ComponentPosition:%s:%s', $rw, $role), $roles)];
        }
        if (!is_a($class, AbstractComponent::class, true) && !is_a($class, AbstractPageData::class, true)) {
            return [];
        }
        $reflection = new \ReflectionClass($class);
        $shortName = $reflection->getShortName();
        $groups = [];
        do {
            $groups[] = self::resource($reflection->getShortName(), $isRead);
        } while ($reflection = $reflection->getParentClass());

        return [...$groups, ...array_map(static fn (string $role): string => \sprintf('%s:%s', self::resource($shortName, $isRead), $role), $roles)];
    }

    public static function resource(string $shortName, bool $isRead): string
    {
        return \sprintf('%s:%s:%s', $shortName, CwaResourceLoader::GROUP_NAME, $isRead ? 'read' : 'write');
    }
}
