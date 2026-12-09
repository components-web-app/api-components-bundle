<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\CoversNamespace;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantCredential;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\CredentialType;

#[CoversNamespace('Silverback\ApiComponentsBundle\Mcp\SignIn')]
final class OneTimeUseTest extends SignInTestCase
{
    public function test_two_requests_that_both_loaded_an_unused_credential_cannot_both_use_it(): void
    {
        $request = $this->createRequest();
        $connection = $this->connections()->create($this->user, $request);
        $this->connections()->addCredential((string) $connection->getId(), CredentialType::Code, 'one-time', $this->clock->now()->modify('+1 minute'));
        $other = self::entityManager($this->entityManager->getConnection());
        self::assertNull($other->getRepository(AssistantCredential::class)->findAll()[0]->usedAt);

        self::assertFalse($this->connections()->useOnce(CredentialType::Refresh, 'one-time'));
        self::assertTrue($this->connections()->useOnce(CredentialType::Code, 'one-time'));
        self::assertFalse($this->connections($other)->useOnce(CredentialType::Code, 'one-time'));
        self::assertSame(0, $this->rows(AssistantConnection::class));
        self::assertSame(0, $this->rows(AssistantCredential::class));
    }

    public function test_a_replay_while_the_first_request_is_issuing_tokens_leaves_it_with_none(): void
    {
        $code = $this->createCode();
        $other = self::entityManager($this->entityManager->getConnection());
        $replay = null;
        $this->entityManager->getEventManager()->addEventListener(Events::prePersist, new class(function () use (&$replay, $code, $other): void {
            $replay ??= $this->redeem($code, $this->server($other));
        }) {
            public function __construct(private readonly \Closure $callback)
            {
            }

            public function prePersist(PrePersistEventArgs $eventArgs): void
            {
                ($this->callback)();
            }
        });

        $first = $this->redeem($code);

        self::assertSame('invalid_grant', $replay['error']);
        self::assertSame('invalid_grant', $first['error']);
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM assistant_credential'));
        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM assistant_connection'));
    }

    public function test_two_requests_that_both_loaded_a_pending_request_cannot_both_decide_it(): void
    {
        $request = $this->createRequest();
        $other = self::entityManager($this->entityManager->getConnection());
        $loadedElsewhere = $this->requests($other)->findUndecided($request->id, 'browser');

        self::assertTrue($this->requests()->decide($request));
        self::assertFalse($this->requests($other)->decide($loadedElsewhere));
        self::assertFalse($this->requests($other)->refuse($loadedElsewhere));
    }

    public function test_a_refused_request_cannot_be_decided(): void
    {
        $request = $this->createRequest();

        self::assertTrue($this->requests()->refuse($request));
        self::assertFalse($this->requests()->refuse($request));
        self::assertFalse($this->requests()->decide($request));
    }
}
