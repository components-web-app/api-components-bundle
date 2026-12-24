<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Model\CollaborationState;

use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class CollaborationStateWrite
{
    public function __construct(
        #[Groups([self::COMPONENT_WRITE_GROUP, self::PAGE_DATA_WRITE_GROUP])]
        #[Assert\NotBlank]
        #[Assert\Length(max: CollaborationState::STATE_MAX_LENGTH)]
        public ?string $state = null,
        #[Groups([self::COMPONENT_WRITE_GROUP, self::PAGE_DATA_WRITE_GROUP])]
        #[Assert\NotNull]
        #[Assert\Length(max: 255)]
        public ?string $htmlHash = null,
        #[Groups([self::COMPONENT_WRITE_GROUP, self::PAGE_DATA_WRITE_GROUP])]
        #[Assert\Range(min: 1, max: 2147483647)]
        public ?int $version = null,
    ) {
    }

    public const string COMPONENT_WRITE_GROUP = 'AbstractComponent:cwa_resource:write';

    public const string PAGE_DATA_WRITE_GROUP = 'AbstractPageData:cwa_resource:write';
}
