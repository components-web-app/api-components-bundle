<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\AuditLog;

use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Cwa\ApiBundle\Security\AttemptCounter;
use Doctrine\DBAL\Exception as DBALException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureExceptionInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

final readonly class AuditLogUpdatePublisher
{
    public const string TYPE = 'CwaAuditLogUpdate';
    public const int INTERVAL_SECONDS = 5;
    private const string KEY = 'audit_log_update';

    public function __construct(
        private MercureAuthorization $mercureAuthorization,
        private HubInterface $hub,
        private AttemptCounter $counter,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function publish(): void
    {
        $topic = $this->mercureAuthorization->getAuditLogTopic();
        if (null === $topic || !$this->isDue()) {
            return;
        }
        try {
            $this->hub->publish(new Update($topic, json_encode(['@type' => self::TYPE], \JSON_THROW_ON_ERROR), true));
        } catch (MercureExceptionInterface|HttpClientExceptionInterface $exception) {
            $this->logger?->error('The security log update could not be published: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);
        }
    }

    private function isDue(): bool
    {
        try {
            return $this->counter->consume(self::KEY, 1, self::INTERVAL_SECONDS)->isAccepted();
        } catch (DBALException|\LogicException) {
            return true;
        }
    }
}
