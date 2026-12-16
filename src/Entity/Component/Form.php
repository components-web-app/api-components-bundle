<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Entity\Component;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Cwa\ApiBundle\Annotation as Cwa;
use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Cwa\ApiBundle\DataProvider\StateProvider\FormStateProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Utility\TimestampedTrait;
use Cwa\ApiBundle\Model\Form\FormView;
use Cwa\ApiBundle\Validator\Constraints as AcbAssert;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Mapping\ClassMetadata;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[Cwa\Timestamped]
#[ORM\Entity]
#[ApiResource(
    provider: FormStateProvider::class,
    operations: [
        new GetCollection(),
        new Post(),
        new Get(),
        new Delete(),
        new Put(),
        new Patch(),
        new Patch(
            name: '_api_/forms/{id}/submit{._format}_patch',
            uriTemplate: '/forms/{id}/submit{._format}',
            read: true,
            deserialize: false,
            validate: false,
            write: false,
            serialize: true,
            requirements: ['id' => '[^/]+'],
            extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false],
        ),
        new Post(
            name: '_api_/forms/{id}/submit{._format}_post',
            uriTemplate: '/forms/{id}/submit{._format}',
            read: true,
            deserialize: false,
            validate: false,
            write: false,
            serialize: true,
            requirements: ['id' => '[^/]+'],
            extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false],
        ),
    ]
)]
class Form extends AbstractComponent
{
    use TimestampedTrait;

    #[ORM\Column(nullable: false)]
    #[Assert\Length(max: 255)]
    public string $formType;

    #[ApiProperty(writable: false)]
    public ?FormView $formView = null;

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraints(
            'formType',
            [
                new Assert\NotBlank(),
                new AcbAssert\FormTypeClass(),
            ]
        );
    }
}
