<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkInterface;
use Silverback\ApiComponentsBundle\Entity\Utility\LinkTrait;

#[ApiResource(mercure: true)]
#[ORM\Entity]
class DummyNavigationLink extends AbstractDummyAppComponent implements LinkInterface
{
    use LinkTrait;

    #[ORM\Column(nullable: true)]
    public ?string $label = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $eventDate = null;

    #[ORM\Column(nullable: true)]
    private ?string $internalNote = null;

    public function getInternalNote(): ?string
    {
        return $this->internalNote;
    }

    public function setInternalNote(?string $internalNote): self
    {
        $this->internalNote = $internalNote;

        return $this;
    }
}
