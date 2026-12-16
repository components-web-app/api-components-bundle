<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\AuditLog\Alert;

use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Exception\MailerTransportException;
use Cwa\ApiBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\RelativeUrlPath;
use Cwa\ApiBundle\Repository\User\UserRepositoryInterface;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Utility\EmailRecipientList;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\InvalidArgumentException as MimeInvalidArgumentException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final readonly class AuditLogAlertMailer
{
    public const string DEFAULT_ADMIN_PAGE_PATH = '/_cwa/settings#security';

    /**
     * @param list<string>|string|null $recipients
     */
    public function __construct(
        private MailerInterface $mailer,
        private AuditLogAlertEmailFactory $emailFactory,
        private RefererUrlResolver $urlResolver,
        private UserRepositoryInterface $userRepository,
        private RoleHierarchyInterface $roleHierarchy,
        private array|string|null $recipients = null,
        private string $adminPagePath = self::DEFAULT_ADMIN_PAGE_PATH,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function send(AuditLogAlert $alert, array $entry): bool
    {
        $recipients = $this->recipients($alert);
        if ([] === $recipients) {
            return false;
        }
        try {
            $this->mailer->send($this->emailFactory->create($alert, $entry, $recipients, $this->adminUrl($alert)));
        } catch (TransportExceptionInterface $transportException) {
            $exception = new MailerTransportException(\sprintf('The security alert %s was not sent: %s', $alert->rule, $transportException->getMessage()));
            $exception->appendDebug($transportException->getDebug());
            $this->logger?->error($exception->getMessage(), ['exception' => $exception]);

            return false;
        }

        return true;
    }

    /**
     * @return list<Address>
     */
    private function recipients(AuditLogAlert $alert): array
    {
        $configured = \is_string($this->recipients) ? EmailRecipientList::split($this->recipients) : $this->recipients ?? [];
        $configured = array_values(array_filter(array_map('trim', $configured), static fn (string $recipient): bool => '' !== $recipient));
        if ([] === $configured) {
            return $this->userAdmins();
        }
        $addresses = [];
        foreach ($configured as $recipient) {
            try {
                $addresses[] = Address::create($recipient);
            } catch (RfcComplianceException|MimeInvalidArgumentException $exception) {
                $this->logger?->error(\sprintf('The security alert %s was not sent: the recipient `%s` is not a valid email address', $alert->rule, $recipient), ['exception' => $exception]);

                return [];
            }
        }

        return $addresses;
    }

    /**
     * @return list<Address>
     */
    private function userAdmins(): array
    {
        $addresses = [];
        foreach ($this->userRepository->findEnabledAccountStates() as $state) {
            $emailAddress = $state['emailAddress'] ?? null;
            if (!\is_string($emailAddress) || '' === $emailAddress || !\in_array(AdminRoles::USER_ADMIN, $this->roleHierarchy->getReachableRoleNames($state['roles']), true)) {
                continue;
            }
            try {
                $addresses[] = new Address($emailAddress);
            } catch (RfcComplianceException $exception) {
                $this->logger?->warning(\sprintf('A user admin is not sent security alerts: `%s` is not a valid email address', $emailAddress), ['exception' => $exception]);
            }
        }

        return $addresses;
    }

    private function adminUrl(AuditLogAlert $alert): ?string
    {
        try {
            return $this->urlResolver->getDefaultOriginUrl(RelativeUrlPath::fromConfiguration($this->adminPagePath));
        } catch (InvalidArgumentException $exception) {
            $this->logger?->warning(\sprintf('The security alert %s is sent without a link to the security log: %s', $alert->rule, $exception->getMessage()), ['exception' => $exception]);

            return null;
        }
    }
}
