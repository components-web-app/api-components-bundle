<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Utility\IdTrait;
use Doctrine\ORM\Mapping as ORM;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Timestamped(createdAtField: 'customCreatedAt', modifiedAtField: 'customModifiedAt')]
#[ApiResource]
#[ORM\Entity]
class DummyCustomTimestamped
{
    use IdTrait;

    private ?\DateTimeImmutable $customCreatedAt = null;

    public ?\DateTime $customModifiedAt = null;

    public function setCustomCreatedAt(\DateTimeImmutable $customCreatedAt): self
    {
        if (!$this->customCreatedAt) {
            $this->customCreatedAt = $customCreatedAt;
        }

        return $this;
    }

    public function getCustomCreatedAt(): ?\DateTimeImmutable
    {
        return $this->customCreatedAt;
    }

    public function setCustomModifiedAt(\DateTime $customModifiedAt): self
    {
        $this->customModifiedAt = $customModifiedAt;

        return $this;
    }

    public function getCustomModifiedAt(): ?\DateTime
    {
        return $this->customModifiedAt;
    }
}
