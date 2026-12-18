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

use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\QueryParameter;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Doctrine\ORM\Mapping as ORM;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ApiResource(parameters: ['order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['title'])])]
#[ORM\Entity]
#[Cwa\RoutePrefix('/announcements')]
class AnnouncementPageData extends AbstractPageData
{
}
