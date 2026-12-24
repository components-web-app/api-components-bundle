<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\Utility;

use ApiPlatform\Metadata\ApiProperty;
use Cwa\ApiBundle\Model\CollaborationState\CollaborationStateWrite;
use Cwa\ApiBundle\Validator\Constraints as AcbAssert;
use Symfony\Component\Validator\Constraints as Assert;

trait CollaborationStatesTrait
{
    /**
     * @var array<string, CollaborationStateWrite> the collaboration state of each field this write changes, saved with it or not at all
     */
    #[ApiProperty(readable: false, writable: true)]
    #[Assert\Valid]
    #[AcbAssert\CollaborationStatesWritten]
    private array $collaborationStates = [];

    /**
     * @param array<string, CollaborationStateWrite> $collaborationStates
     */
    public function setCollaborationStates(array $collaborationStates): static
    {
        $this->collaborationStates = $collaborationStates;

        return $this;
    }

    /**
     * @return array<string, CollaborationStateWrite>
     */
    public function collaborationStatesToWrite(): array
    {
        return $this->collaborationStates;
    }

    public function clearCollaborationStates(): void
    {
        $this->collaborationStates = [];
    }
}
