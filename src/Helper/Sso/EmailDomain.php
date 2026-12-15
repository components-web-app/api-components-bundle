<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

final class EmailDomain
{
    public static function of(?string $emailAddress): ?string
    {
        if (null === $emailAddress) {
            return null;
        }
        $at = strrpos($emailAddress, '@');
        if (false === $at || 0 === $at || $at === \strlen($emailAddress) - 1) {
            return null;
        }

        return mb_strtolower(substr($emailAddress, $at + 1));
    }

    /**
     * @param list<string> $domains
     */
    public static function isIn(?string $emailAddress, array $domains): bool
    {
        $domain = self::of($emailAddress);

        return null !== $domain && \in_array($domain, array_map(mb_strtolower(...), $domains), true);
    }
}
