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

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReaderInterface;
use Cwa\ApiBundle\Mcp\SignIn\Security\AssistantToken;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final readonly class ToolChangeHistoryReader implements ChangeHistoryReaderInterface
{
    public function __construct(
        private ChangeHistoryReaderInterface $reader,
        private RequestStack $requestStack,
        private TokenStorageInterface $tokenStorage,
        private IriConverterInterface $iriConverter,
    ) {
    }

    public function list(?string $resource, ?string $userIri, ?string $kind, int $page, ?string $q = null, ?\DateTimeImmutable $after = null, ?\DateTimeImmutable $before = null): array
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!ToolRequest::isReadByTool($request)) {
            return $this->reader->list($resource, $userIri, $kind, $page, $q, $after, $before);
        }
        $mine = $request?->query->all()['mine'] ?? null;
        if (null !== $mine && !\is_string($mine)) {
            throw new BadRequestHttpException('A filter must be a single value.');
        }
        $userIri = null;
        if ('true' === $mine) {
            $userIri = $this->callerIri();
            if (null === $userIri) {
                return ['totalItems' => 0, 'entries' => []];
            }
        }
        $result = $this->reader->list($resource, $userIri, $kind, $page, $q, $after, $before);

        return ['totalItems' => $result['totalItems'], 'entries' => array_map($this->forTool(...), $result['entries'])];
    }

    public function find(string $id, bool $unfiltered = false): ?array
    {
        $entry = $this->reader->find($id, $unfiltered);

        return null === $entry || $unfiltered || !ToolRequest::isReadByTool($this->requestStack->getCurrentRequest()) ? $entry : $this->forTool($entry);
    }

    public function latest(string $iri): ?array
    {
        $entry = $this->reader->latest($iri);

        return null === $entry || !ToolRequest::isReadByTool($this->requestStack->getCurrentRequest()) ? $entry : $this->forTool($entry);
    }

    public function versionAt(string $iri, ?string $resourceId, int $sequence, string $id, array $fields, bool $includesEntry = true): array
    {
        return $this->reader->versionAt($iri, $resourceId, $sequence, $id, $fields, $includesEntry);
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function forTool(array $entry): array
    {
        $user = $entry['user'];
        $agent = $entry['agent'];
        $entry['user'] = \is_array($user) ? ['self' => $this->isCaller($user['@id'] ?? null)] : null;
        $entry['contributors'] = array_map(fn (mixed $contributor): array => ['self' => \is_array($contributor) && $this->isCaller($contributor['@id'] ?? null)], \is_array($entry['contributors'] ?? null) ? array_values($entry['contributors']) : []);
        $entry['agent'] = match (true) {
            !\is_array($agent) => null,
            $this->isCallersConnection($agent['id'] ?? null) => ['self' => true, 'name' => $agent['name'] ?? null],
            default => ['self' => false, 'name' => null],
        };

        return $entry;
    }

    private function isCaller(mixed $userIri): bool
    {
        $callerIri = $this->callerIri();

        return null !== $callerIri && $userIri === $callerIri;
    }

    private function callerIri(): ?string
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof AbstractUser || null === $user->getId()) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($user);
        } catch (ExceptionInterface) {
            return null;
        }
    }

    private function isCallersConnection(mixed $agentId): bool
    {
        $token = $this->tokenStorage->getToken();

        return \is_string($agentId) && $token instanceof AssistantToken && $token->hasAttribute(AssistantToken::CONNECTION) && $agentId === $token->getAttribute(AssistantToken::CONNECTION);
    }
}
