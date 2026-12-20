<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security\Voter;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentPlacements;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Helper\Route\RouteReachabilityResolver;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Utility\ClassMetadataTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class ComponentVoter extends Voter
{
    use ClassMetadataTrait;

    public const READ_COMPONENT = 'read_component';

    public function __construct(
        private readonly PageDataProvider $pageDataProvider,
        private readonly IriConverterInterface $iriConverter,
        private readonly SubRequestKernel $subRequestKernel,
        private readonly RequestStack $requestStack,
        private readonly PublishableStatusChecker $publishableStatusChecker,
        ManagerRegistry $registry,
        private readonly RouteReachabilityResolver $reachabilityResolver,
        private readonly ComponentPlacements $componentPlacements,
        private readonly ?ResourceAccessCheckerInterface $resourceAccessChecker = null,
        private readonly ?string $securityStr = null,
    ) {
        $this->initRegistry($registry);
    }

    protected function supports($attribute, $subject): bool
    {
        return self::READ_COMPONENT === $attribute && $subject instanceof AbstractComponent;
    }

    /**
     * @param AbstractComponent $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request) {
            return true;
        }

        $subject = $this->getPublishedSubject($subject);

        ['pages' => $pages, 'pageData' => $pageData, 'heldBack' => $heldBack, 'isBinned' => $isBinned] = $this->componentPlacements->find($subject);

        $routeVoteResult = $this->voteByRoute($pages);
        if ($routeVoteResult) {
            return true;
        }

        $pageDataResult = $this->voteByPageData($pageData, $request);
        if ($pageDataResult) {
            return true;
        }

        $pageTemplateResult = $this->voteByPageTemplate($pages, $request);
        if ($pageTemplateResult) {
            return true;
        }

        if (null === $routeVoteResult && null === $pageDataResult && null === $pageTemplateResult) {
            if ($isBinned) {
                return $this->publishableStatusChecker->isGranted($subject);
            }
            if (!$heldBack) {
                return true;
            }
        }

        return $this->isGrantedWithoutRoute($subject);
    }

    private function isGrantedWithoutRoute(AbstractComponent $subject): bool
    {
        if (!$this->securityStr || !$this->resourceAccessChecker) {
            return true;
        }

        return $this->resourceAccessChecker->isGranted($subject::class, $this->securityStr);
    }

    private function voteByPageTemplate($pages, Request $request): ?bool
    {
        if (!\count($pages)) {
            return null;
        }
        $pageDataByPagesComponentUsedIn = $this->pageDataProvider->findPageDataResourcesByPages($pages);
        foreach ($pageDataByPagesComponentUsedIn as $pageData) {
            if ($this->isPageDataReachableResource($pageData, $request)) {
                return true;
            }
        }

        return \count($pageDataByPagesComponentUsedIn) ? false : null;
    }

    /**
     * @param list<AbstractPageData> $pageData
     */
    private function voteByPageData(array $pageData, Request $request): ?bool
    {
        foreach ($pageData as $pageDataResource) {
            if ($this->isPageDataReachableResource($pageDataResource, $request)) {
                return true;
            }
        }

        return [] === $pageData ? null : false;
    }

    private function voteByRoute($pages): ?bool
    {
        if (!\count($pages)) {
            return null;
        }

        foreach ($pages as $page) {
            if ($this->reachabilityResolver->isReachable($page)) {
                return true;
            }
        }

        return false;
    }

    private function getPublishedSubject($subject)
    {
        $publishableAttributeReader = $this->publishableStatusChecker->getAttributeReader();
        if ($publishableAttributeReader->isConfigured($subject) && !$this->publishableStatusChecker->isActivePublishedAt($subject)) {
            $configuration = $publishableAttributeReader->getConfiguration($subject);
            $classMetadata = $this->getClassMetadata($subject);

            $publishedResourceAssociation = $classMetadata->getFieldValue($subject, $configuration->associationName);
            if ($publishedResourceAssociation) {
                return $publishedResourceAssociation;
            }
        }

        return $subject;
    }

    private function isPageDataReachableResource(AbstractPageData $pageData, Request $request): bool
    {
        $path = $this->iriConverter->getIriFromResource($pageData);

        return $this->isPathReachable($path, $request);
    }

    private function isPathReachable(string $path, Request $request): bool
    {
        $serverVars = $request->server->all();
        if (isset($serverVars['HTTP_ACCEPT'])) {
            $serverVars['HTTP_ACCEPT'] = 'application/ld+json,application/json,text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
        }
        $subRequest = Request::create(
            $path,
            Request::METHOD_GET,
            [],
            $request->cookies->all(),
            [],
            $serverVars,
            null
        );

        try {
            $this->subRequestKernel->handle($subRequest);

            return true;
        } catch (\Exception $e) {
            if ($e instanceof NotEncodableValueException) {
                return false;
            }
            if (\in_array($e->getCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN], true)) {
                return false;
            }
            if ($e instanceof HttpExceptionInterface && \in_array($e->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN, Response::HTTP_NOT_FOUND], true)) {
                return false;
            }
            throw $e;
        }
    }
}
