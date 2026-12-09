<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

use Silverback\ApiComponentsBundle\Annotation\Publishable;

final readonly class PublishablePermissions
{
    public function __construct(private string $draftPermission, private string $publishPermission)
    {
    }

    public function publish(?Publishable $configuration): string
    {
        return $configuration->isGranted ?? $this->publishPermission;
    }

    public function draft(?Publishable $configuration): string
    {
        $draft = $configuration->draftGranted ?? $configuration->isGranted ?? $this->draftPermission;
        $publish = $this->publish($configuration);

        return $draft === $publish ? $draft : \sprintf('(%s) or (%s)', $draft, $publish);
    }
}
