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
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\HttpCachePurgeStateProcessor;
use Silverback\ApiComponentsBundle\Utility\CacheTag;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource]
#[Post(
    uriTemplate: '/http_cache/purge',
    status: 204,
    output: false,
    inputFormats: ['jsonld' => ['application/ld+json'], 'json' => ['application/json']],
    denormalizationContext: ['groups' => [self::WRITE_GROUP], 'allow_extra_attributes' => false],
    security: "is_granted('ROLE_CMS_ADMIN')",
    collectDenormalizationErrors: true,
    processor: HttpCachePurgeStateProcessor::class,
)]
#[Assert\Expression('(this.all === true and this.paths === null and this.tags === null) or (this.all === null and (this.paths !== null or this.tags !== null))', message: self::NOTHING_TO_PURGE_MESSAGE)]
final class HttpCachePurge
{
    public const string WRITE_GROUP = 'HttpCachePurge:write';
    public const string NOTHING_TO_PURGE_MESSAGE = 'Send "all": true, or "paths", "tags" or both, never "all" with them.';
    public const string PATH_MESSAGE = 'A path must start with "/".';
    public const string NOT_A_LIST_MESSAGE = 'This value should be a non-empty list of strings.';

    #[Groups([self::WRITE_GROUP])]
    public ?bool $all = null;

    /**
     * @var list<string>|null
     */
    #[Groups([self::WRITE_GROUP])]
    #[Assert\Type('list', message: self::NOT_A_LIST_MESSAGE)]
    #[Assert\Count(min: 1, minMessage: self::NOT_A_LIST_MESSAGE)]
    #[Assert\All([new Assert\Type('string'), new Assert\Regex('#^/#', message: self::PATH_MESSAGE)])]
    public ?array $paths = null;

    /**
     * @var list<string>|null
     */
    #[Groups([self::WRITE_GROUP])]
    #[Assert\Type('list', message: self::NOT_A_LIST_MESSAGE)]
    #[Assert\Count(min: 1, minMessage: self::NOT_A_LIST_MESSAGE)]
    #[Assert\All([new Assert\Type('string'), new Assert\NotBlank(message: CacheTag::EMPTY_MESSAGE), new Assert\Regex(CacheTag::SEPARATOR_PATTERN, message: CacheTag::SPLIT_MESSAGE, match: false)])]
    public ?array $tags = null;
}
