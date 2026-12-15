<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Privacy;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;

final readonly class ErasedUser
{
    /**
     * @param list<string> $names
     */
    public function __construct(
        public ?string $id,
        public ?string $iri,
        public array $names,
    ) {
    }

    public static function of(AbstractUser $user, ?string $iri): self
    {
        return new self(null === $user->getId() ? null : strtolower((string) $user->getId()), $iri, self::names([$user->getUsername(), $user->getEmailAddress(), $user->getNewEmailAddress()]));
    }

    /**
     * @param list<?string> $names
     *
     * @return list<string>
     */
    public static function names(array $names): array
    {
        $unique = [];
        foreach ($names as $name) {
            $name = null === $name ? '' : trim($name);
            if ('' !== $name) {
                $unique[mb_strtolower($name)] ??= $name;
            }
        }

        return array_values($unique);
    }
}
