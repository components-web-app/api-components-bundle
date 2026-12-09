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

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAllowedHost;

final readonly class AllowedHosts
{
    /**
     * @param list<string> $builtIn
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        public array $builtIn,
    ) {
    }

    public function isAllowed(AbstractUser $user, string $host): bool
    {
        return AssistantHost::isLoopback($host)
            || \in_array($host, $this->builtIn, true)
            || null !== $this->find($user, ['host' => $host]);
    }

    /**
     * @return list<AssistantAllowedHost>
     */
    public function of(AbstractUser $user): array
    {
        return $this->entityManager->getRepository(AssistantAllowedHost::class)->findBy(['user' => $user], ['host' => 'ASC']);
    }

    public function add(AbstractUser $user, string $host): ?AssistantAllowedHost
    {
        if ($this->isAllowed($user, $host)) {
            return null;
        }
        $allowedHost = new AssistantAllowedHost($user, $host);
        $this->entityManager->persist($allowedHost);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $allowedHost;
    }

    public function remove(AbstractUser $user, string $id): ?string
    {
        $allowedHost = $this->find($user, ['id' => $id]);
        if (null === $allowedHost) {
            return null;
        }
        $this->entityManager->remove($allowedHost);
        $this->entityManager->flush();

        return $allowedHost->host;
    }

    /**
     * @param array<string, string> $criteria
     */
    private function find(AbstractUser $user, array $criteria): ?AssistantAllowedHost
    {
        return $this->entityManager->getRepository(AssistantAllowedHost::class)->findOneBy(['user' => $user] + $criteria);
    }
}
