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

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Silverback\ApiComponentsBundle\Annotation as Silverback;
use Silverback\ApiComponentsBundle\ApiPlatform\Parameter\InverseSideIriFilter;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\RouteChildrenStateProvider;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\RouteStateProvider;
use Silverback\ApiComponentsBundle\Entity\Utility\IdTrait;
use Silverback\ApiComponentsBundle\Entity\Utility\TimestampedTrait;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Validator\Constraints\RoutePathCharacters;
use Silverback\ApiComponentsBundle\Validator\Constraints\RoutePathStart;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Although a user will be able to get the routes and the tree of data down to getting the ID for a component
 * fetching a component will be restricted based on the route it is within.
 *
 * @author Daniel West <daniel@silverback.is>
 */
#[ORM\Entity(repositoryClass: RouteRepository::class)]
#[ORM\Table(name: 'route')]
#[Assert\Expression(
    '!(this.getPage() == null & this.getPageData() == null & this.getRedirect() == null)',
    message: 'Please specify either page, pageData or redirect.'
)]
#[Assert\Expression(
    '!(this.getPage() != null & this.getPageData() != null)',
    message: 'Please specify either page or pageData, not both.'
)]
#[RoutePathStart]
#[UniqueEntity('name', 'This route name is already in use.')]
#[UniqueEntity('path', 'This path is already in use.')]
#[ApiResource(
    mercure: true,
    paginationClientItemsPerPage: true,
    provider: RouteStateProvider::class
)]
#[Post]
#[GetCollection(
    paginationClientEnabled: true,
    order: ['createdAt' => 'DESC'],
    parameters: [
        'search' => new QueryParameter(filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())), properties: ['path']),
        'order[:property]' => new QueryParameter(filter: new SortFilter(), properties: ['createdAt', 'path']),
        'pages' => new QueryParameter(filter: new InverseSideIriFilter(), property: 'page', constraints: [new Assert\Count(max: Route::MAX_ROUTABLE_FILTER_VALUES)], castToArray: true),
        'pageData' => new QueryParameter(filter: new InverseSideIriFilter(), property: 'pageData', constraints: [new Assert\Count(max: Route::MAX_ROUTABLE_FILTER_VALUES)], castToArray: true),
    ],
)]
#[Delete(requirements: Route::API_REQUIREMENTS, security: Route::API_SECURITY)]
#[Put(requirements: Route::API_REQUIREMENTS, security: Route::API_SECURITY)]
#[Patch(requirements: Route::API_REQUIREMENTS, security: Route::API_SECURITY)]
#[Get(requirements: Route::API_REQUIREMENTS, security: Route::API_SECURITY)]
#[Get(uriTemplate: '/route_redirects/{id}{._format}', name: Route::REDIRECTS_OPERATION_NAME, requirements: Route::API_REQUIREMENTS, normalizationContext: ['groups' => ['Route:redirect:read']], security: Route::API_SECURITY)]
#[Get(uriTemplate: '/route_children/{id}{._format}', requirements: Route::API_REQUIREMENTS, provider: RouteChildrenStateProvider::class, security: "is_granted('ROLE_CMS_ADMIN')")]
#[Silverback\Timestamped]
class Route
{
    use IdTrait;
    use TimestampedTrait;

    public const int MAX_ROUTABLE_FILTER_VALUES = 100;
    public const string REDIRECTS_OPERATION_NAME = '_api_route_redirects';
    public const string EMBEDDED_WRITE_GROUP = 'Route:embedded:write';

    private const array API_REQUIREMENTS = ['id' => '(.+)'];
    private const string API_SECURITY = "is_granted('read_route', object)";
    private const string API_PUBLICATION_SECURITY = "is_granted('ROLE_CMS_ADMIN')";

    #[ORM\Column(name: 'route', unique: true)]
    #[Assert\NotBlank]
    #[Groups(['Route:redirect:read', self::EMBEDDED_WRITE_GROUP])]
    #[Assert\Length(max: 255)]
    #[RoutePathCharacters]
    private string $path = '';

    #[ORM\Column(unique: true)]
    #[Assert\NotNull]
    #[Groups(['Route:redirect:read', self::EMBEDDED_WRITE_GROUP])]
    #[Assert\Length(max: 255)]
    private string $name;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'redirectedFrom', fetch: 'EAGER')]
    #[ORM\JoinColumn(name: 'redirect', onDelete: 'CASCADE', nullable: true)]
    #[Groups(['Route:redirect:read'])]
    private ?Route $redirect = null;

    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'redirect', cascade: ['remove'])]
    #[ORM\OrderBy(['path' => 'ASC'])]
    #[Groups(['Route:redirect:read'])]
    private Collection $redirectedFrom;

    #[ORM\OneToOne(targetEntity: Page::class, mappedBy: 'route')]
    #[Groups(['Route:manifest:read', 'Route:redirect:read'])]
    private ?Page $page = null;

    #[ORM\OneToOne(targetEntity: AbstractPageData::class, mappedBy: 'route')]
    #[Groups(['Route:manifest:read', 'Route:redirect:read'])]
    private ?AbstractPageData $pageData = null;

    #[ORM\Column(name: 'live_at', type: 'datetime_immutable', nullable: true, options: ['default' => 'CURRENT_TIMESTAMP'])]
    #[ApiProperty(security: self::API_PUBLICATION_SECURITY, securityPostDenormalize: self::API_PUBLICATION_SECURITY)]
    #[Groups(['Route:redirect:read', self::EMBEDDED_WRITE_GROUP])]
    private ?\DateTimeImmutable $liveAt = null;

    #[ORM\Column(name: 'live_until', type: 'datetime_immutable', nullable: true)]
    #[ApiProperty(security: self::API_PUBLICATION_SECURITY, securityPostDenormalize: self::API_PUBLICATION_SECURITY)]
    #[Groups(['Route:redirect:read', self::EMBEDDED_WRITE_GROUP])]
    #[Assert\Expression('value === null or this.getLiveAt() === null or value > this.getLiveAt()', message: 'The route must stop being live after it goes live.')]
    private ?\DateTimeImmutable $liveUntil = null;

    #[ApiProperty(readable: false)]
    public bool $cascadeChildPaths = false;

    public function __construct()
    {
        $this->redirectedFrom = new ArrayCollection();
        $this->liveAt = new \DateTimeImmutable();
    }

    public function getLiveAt(): ?\DateTimeImmutable
    {
        return $this->liveAt;
    }

    public function setLiveAt(?\DateTimeImmutable $liveAt): self
    {
        $this->liveAt = $liveAt;

        return $this;
    }

    public function getLiveUntil(): ?\DateTimeImmutable
    {
        return $this->liveUntil;
    }

    public function setLiveUntil(?\DateTimeImmutable $liveUntil): self
    {
        $this->liveUntil = $liveUntil;

        return $this;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function setPath(string $path): self
    {
        if ('' !== $path && !str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $this->path = $path;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function getRedirect(): ?self
    {
        return $this->redirect;
    }

    public function setRedirect(?self $redirect): self
    {
        $this->redirect = $redirect;
        if ($redirect) {
            $redirect->addRedirectedFrom($this);
        }

        return $this;
    }

    /**
     * @return Collection|Route[]
     */
    public function getRedirectedFrom()
    {
        return $this->redirectedFrom;
    }

    /**
     * @param array|Collection $redirectedFrom
     */
    public function setRedirectedFrom($redirectedFrom): self
    {
        $isArray = \is_array($redirectedFrom);
        if (!$isArray && !$redirectedFrom instanceof Collection) {
            throw new \InvalidArgumentException('setRedirectedFrom requires an array or Collection');
        }
        $this->redirectedFrom = $isArray ? new ArrayCollection($redirectedFrom) : $redirectedFrom;

        return $this;
    }

    public function addRedirectedFrom(self $redirectedFrom): self
    {
        if (!$this->redirectedFrom->contains($redirectedFrom)) {
            $this->redirectedFrom->add($redirectedFrom);
        }

        return $this;
    }

    public function getPage(): ?Page
    {
        return $this->page;
    }

    public function setPage(?Page $page): self
    {
        $this->page = $page;
        if ($this->page) {
            $this->page->setRoute($this);
        }

        return $this;
    }

    public function getPageData(): ?AbstractPageData
    {
        return $this->pageData;
    }

    public function setPageData(?AbstractPageData $pageData): self
    {
        $this->pageData = $pageData;
        if ($this->pageData) {
            $this->pageData->setRoute($this);
        }

        return $this;
    }

    #[Groups(['Route:cwa_resource:read:role_cms_admin'])]
    public function getAssociatedResources()
    {
        return $this->associatedResourcesFor($this->page, $this->pageData);
    }

    public function associatedResourcesFor(?Page $page, ?AbstractPageData $pageData): array
    {
        return [
            'redirect' => $this->redirect?->path,
            'page' => $page?->reference,
            'pageData' => $pageData?->getTitle(),
            'pageDataType' => $pageData ? $pageData::class : null,
        ];
    }
}
