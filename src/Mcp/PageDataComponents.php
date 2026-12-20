<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PropertyAccess\PropertyAccess;

final readonly class PageDataComponents
{
    private const int MAX_ATTEMPTS = 3;
    private const string PUBLIC_PAGE_DATA = 'Visitors can see this page data, now or on a scheduled date. An admin has to add the component in the CMS.';

    public function __construct(
        private ContentApi $contentApi,
        private ContentIriResolver $iriResolver,
        private PageDataTypes $pageDataTypes,
        private PublishableComponents $publishableComponents,
        private HiddenContentChecker $hiddenContentChecker,
        private LiveChanges $liveChanges,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param class-string<AbstractComponent> $class
     */
    public function assertPlace(string $iri, string $property, string $class, string $type): void
    {
        $pageData = $this->iriResolver->resource($iri, AbstractPageData::class);
        $this->pageDataTypes->assertAccepts($pageData::class, $property, $class, $type);
        if (!$this->publishableComponents->isPublishable($class)) {
            throw new ToolRefusedException(\sprintf('%s has no drafts, so visitors could read it before it is linked. An admin has to add it in the CMS.', $type), Response::HTTP_CONFLICT);
        }
        $this->assertEmpty($pageData, $property);
        if (!$this->liveChanges->isAllowed() && !$this->hiddenContentChecker->isPageHidden($pageData)) {
            throw new ToolRefusedException(self::PUBLIC_PAGE_DATA, Response::HTTP_CONFLICT);
        }
    }

    public function link(string $iri, string $property, ToolResponse $created): ToolResponse
    {
        $component = json_decode((string) $created->response->getContent(), true)['@id'];
        try {
            $this->write($iri, $property, $component);
        } catch (\Throwable $exception) {
            $isRefused = $exception instanceof ToolRefusedException;
            if (!$isRefused) {
                $this->logger?->error('A component created by an assistant could not be linked to its page data.', ['exception' => $exception]);
            }

            throw new ToolRefusedException(\sprintf('The component was saved as the draft %s, but %s of %s does not hold it: %s An admin can remove the draft in the CMS.', $component, $property, $iri, $isRefused ? rtrim($exception->getMessage(), '.') . '.' : 'the site failed to save the link.'), $isRefused ? $exception->status : Response::HTTP_INTERNAL_SERVER_ERROR, $iri);
        }

        return $created->withNote(\sprintf('It is a draft in %s of %s. An admin has to publish it.', $property, $iri));
    }

    private function write(string $iri, string $property, string $component): void
    {
        for ($attempt = 1;; ++$attempt) {
            $pageData = $this->iriResolver->resource($iri, AbstractPageData::class);
            $this->assertEmpty($pageData, $property);
            try {
                $this->contentApi->patch($iri, [$property => $component], $pageData->getResourceVersion());

                return;
            } catch (ToolRefusedException $exception) {
                if (Response::HTTP_PRECONDITION_FAILED !== $exception->status || self::MAX_ATTEMPTS === $attempt) {
                    throw $exception;
                }
            }
        }
    }

    private function assertEmpty(AbstractPageData $pageData, string $property): void
    {
        $held = PropertyAccess::createPropertyAccessor()->getValue($pageData, $property);
        if (null !== $held) {
            throw new ToolRefusedException(\sprintf('%s already holds %s. Change it with update_component.', $property, $this->iriResolver->iri($held)), Response::HTTP_CONFLICT);
        }
    }
}
