<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Core;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Repository\Core\SiteConfigParameterRepository;
use Silverback\ApiComponentsBundle\Security\Voter\SiteConfigParameterVoter;
use Silverback\ApiComponentsBundle\Validator\Constraints\IdleTimeoutRolesSiteSettingValue;
use Silverback\ApiComponentsBundle\Validator\Constraints\IdleTimeoutSiteSettingValue;
use Silverback\ApiComponentsBundle\Validator\Constraints\TwoFactorSetupSkipSiteSettingValue;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @author Daniel West <daniel@silverback.is>
 */
#[ORM\Entity(repositoryClass: SiteConfigParameterRepository::class)]
#[ORM\Table(name: 'site_config_parameter')]
#[ApiResource(
    mercure: true,
    paginationEnabled: false,
)]
#[GetCollection(paginationItemsPerPage: 100)]
#[Post(securityPostDenormalize: SiteConfigParameter::API_SECURITY . ' and ' . SiteConfigParameter::WRITE_SECURITY)]
#[Delete(security: SiteConfigParameter::API_SECURITY . ' and ' . SiteConfigParameter::WRITE_SECURITY)]
#[Put(security: SiteConfigParameter::API_SECURITY . ' and ' . SiteConfigParameter::WRITE_SECURITY, securityPostDenormalize: SiteConfigParameter::WRITE_SECURITY)]
#[Patch(security: SiteConfigParameter::API_SECURITY . ' and ' . SiteConfigParameter::WRITE_SECURITY, securityPostDenormalize: SiteConfigParameter::WRITE_SECURITY)]
#[Get(security: SiteConfigParameter::API_SECURITY)]
#[IdleTimeoutSiteSettingValue]
#[IdleTimeoutRolesSiteSettingValue]
#[TwoFactorSetupSkipSiteSettingValue]
class SiteConfigParameter
{
    private const string API_SECURITY = "is_granted('" . SiteConfigParameterVoter::NAME . "', object)";
    private const string WRITE_SECURITY = "is_granted('" . SiteConfigParameterVoter::WRITE . "', object)";

    #[ORM\Id]
    #[ORM\Column(unique: true, nullable: false)]
    #[ApiProperty(identifier: true)]
    #[Assert\Length(max: 255)]
    private ?string $key = null;

    #[ORM\Column(type: 'json', nullable: true)]
    #[ApiProperty]
    private array|string|null $value = null;

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(string $key): static
    {
        $this->key = $key;

        return $this;
    }

    public function getValue(): array|string|null
    {
        return $this->value;
    }

    public function setValue(array|string|null $value): static
    {
        $this->value = $value;

        return $this;
    }
}
