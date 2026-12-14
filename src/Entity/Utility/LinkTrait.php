<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Utility;

use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Symfony\Component\Validator\Constraints as Assert;

trait LinkTrait
{
    #[ORM\ManyToOne(targetEntity: Route::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Route $route = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Regex('~^(/(?!/)\S*|#\S*|https?://\S+|(mailto|tel):\S+)$~iD', message: 'Enter a path such as /contact, or a full URL.')]
    #[Assert\Length(max: 2048)]
    public ?string $rawPath = null;
}
