<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;

final readonly class AuthorizationRequests
{
    public const int LIFETIME_SECONDS = 600;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    public function create(#[\SensitiveParameter] string $secret, ClientMetadata $client, RedirectUri $redirectUri, string $codeChallenge, ?string $state, string $resource): AssistantAuthorizationRequest
    {
        $request = new AssistantAuthorizationRequest(
            self::randomValue(),
            self::hash($secret),
            $client->id,
            $client->name,
            $client->host,
            $redirectUri->uri,
            $redirectUri->host,
            $codeChallenge,
            $state,
            $resource,
            $this->clock->now()->modify(\sprintf('+%d seconds', self::LIFETIME_SECONDS)),
        );
        $this->entityManager->persist($request);
        $this->entityManager->flush();

        return $request;
    }

    public function findUndecided(string $id, #[\SensitiveParameter] ?string $secret): ?AssistantAuthorizationRequest
    {
        $request = $this->entityManager->find(AssistantAuthorizationRequest::class, $id);
        if (
            null === $request
            || null === $secret
            || !hash_equals($request->secretHash, self::hash($secret))
            || null !== $request->decidedAt
            || $request->expiresAt <= $this->clock->now()
        ) {
            return null;
        }

        return $request;
    }

    public function refuse(AssistantAuthorizationRequest $request): bool
    {
        return 1 === $this->update($request, 'r.isRefused = true', []);
    }

    public function decide(AssistantAuthorizationRequest $request): bool
    {
        return 1 === $this->update($request, 'r.decidedAt = :now', ['now' => $this->clock->now()]);
    }

    public static function randomValue(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @param array<string, \DateTimeImmutable> $parameters
     */
    private function update(AssistantAuthorizationRequest $request, string $change, array $parameters): int
    {
        $query = $this->entityManager->createQuery(\sprintf('UPDATE %s r SET %s WHERE r.id = :id AND r.decidedAt IS NULL AND r.isRefused = false', AssistantAuthorizationRequest::class, $change));
        $query->setParameter('id', $request->id);
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value, 'datetime_immutable');
        }

        return $query->execute();
    }
}
