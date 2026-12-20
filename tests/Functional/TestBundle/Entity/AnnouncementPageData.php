<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\Entity;

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ApiResource(parameters: [
    'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['title']),
    'search' => new QueryParameter(filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())), properties: ['title', 'strapline']),
])]
#[ORM\Entity]
#[Cwa\RoutePrefix('/announcements')]
class AnnouncementPageData extends AbstractPageData
{
    #[ORM\Column(nullable: true)]
    #[Assert\Length(max: 255)]
    public ?string $strapline = null;

    #[ApiProperty(writable: false)]
    #[ORM\Column(nullable: true)]
    public ?string $internalCode = null;

    #[ORM\ManyToOne(targetEntity: DummyPublishableComponent::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?DummyPublishableComponent $text = null;

    #[ORM\ManyToOne(targetEntity: DummyUploadableAndPublishable::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?DummyUploadableAndPublishable $picture = null;
}
