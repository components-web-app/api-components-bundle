<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Exception\ExceptionInterface;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryEntryRepository;
use Ramsey\Uuid\Uuid;

final readonly class ChangeAuthors
{
    /**
     * @param class-string $userClass
     */
    public function __construct(
        private ChangeHistoryEntryRepository $repository,
        private IriConverterInterface $iriConverter,
        private string $userClass,
    ) {
    }

    /**
     * @param list<string> $iris
     *
     * @return array<string, array{'@id': ?string, username: ?string}>
     */
    public function latest(string $kind, array $iris): array
    {
        $authors = [];
        foreach ([] === $iris ? [] : $this->repository->authorsOf($kind, $iris) as ['iri' => $iri, 'user' => $user, 'username' => $username]) {
            if (null !== $user || null !== $username) {
                $authors[$iri] = ['@id' => null === $user ? null : $this->userIri($user), 'username' => $username];
            }
        }

        return $authors;
    }

    private function userIri(string $id): ?string
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        try {
            return $this->iriConverter->getIriFromResource($this->userClass, UrlGeneratorInterface::ABS_PATH, null, ['uri_variables' => ['id' => $id]]);
        } catch (ExceptionInterface) {
            return null;
        }
    }
}
