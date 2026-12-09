<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Session;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Symfony\Contracts\Service\ResetInterface;

final class IdleTimeoutSiteSetting implements ResetInterface
{
    private bool $isRead = false;
    private int|string|null $setting = null;

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    public static function parse(mixed $value): int|string|null
    {
        if (IdleTimeout::SITE_CONFIG_OFF === $value) {
            return IdleTimeout::SITE_CONFIG_OFF;
        }
        if (!\is_string($value) || 1 !== preg_match('/\A[0-9]{1,4}\z/', $value)) {
            return null;
        }
        $minutes = (int) $value;

        return $minutes >= IdleTimeout::MIN_MINUTES && $minutes <= IdleTimeout::MAX_MINUTES ? $minutes : null;
    }

    public function setting(): int|string|null
    {
        if (!$this->isRead) {
            $parameter = $this->registry->getManagerForClass(SiteConfigParameter::class)?->find(SiteConfigParameter::class, IdleTimeout::SITE_CONFIG_KEY);
            $this->setting = self::parse($parameter instanceof SiteConfigParameter ? $parameter->getValue() : null);
            $this->isRead = true;
        }

        return $this->setting;
    }

    public function reset(): void
    {
        $this->isRead = false;
        $this->setting = null;
    }
}
