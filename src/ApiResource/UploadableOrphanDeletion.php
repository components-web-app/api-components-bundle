<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiResource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\UploadableOrphanDeletionStateProcessor;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource]
#[Post(
    uriTemplate: '/uploadable_health/delete',
    status: 200,
    normalizationContext: ['groups' => ['UploadableOrphanDeletion:read']],
    denormalizationContext: ['groups' => ['UploadableOrphanDeletion:write']],
    security: "is_granted('ROLE_CMS_ADMIN')",
    processor: UploadableOrphanDeletionStateProcessor::class,
)]
#[Assert\Expression('(this.all === true) !== (this.paths !== null)', message: 'Send either "paths" or "all": true, not both.')]
final class UploadableOrphanDeletion
{
    /**
     * @var list<string>|null
     */
    #[Groups(['UploadableOrphanDeletion:write'])]
    #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
    public ?array $paths = null;

    #[Groups(['UploadableOrphanDeletion:write'])]
    public bool $all = false;

    /**
     * @param list<array{adapter: string, path: string}> $deleted
     * @param list<array{path: string, reason: string}>  $rejected
     */
    public function __construct(
        #[Groups(['UploadableOrphanDeletion:read'])]
        public array $deleted = [],
        #[Groups(['UploadableOrphanDeletion:read'])]
        public array $rejected = [],
    ) {
    }
}
