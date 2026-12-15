<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Factory\AuditLog;

use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlert;
use Silverback\ApiComponentsBundle\Security\TokenGenerator;
use Silverback\ApiComponentsBundle\Utility\EmailSubject;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;
use Twig\Environment;

final readonly class AuditLogAlertEmailFactory
{
    public const string MESSAGE_ID_PREFIX = 'sal';
    public const string TEMPLATE = '@SilverbackApiComponents/emails/audit_log_alert.html.twig';
    public const string DEFAULT_SUBJECT = 'Security alert on {{ website_name }}';

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        private Environment $twig,
        private string $subject = self::DEFAULT_SUBJECT,
        private array $context = [],
    ) {
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<Address>        $recipients
     */
    public function create(AuditLogAlert $alert, array $entry, array $recipients, ?string $adminUrl): TemplatedEmail
    {
        $context = array_replace($this->context, [
            'rule' => $alert->rule,
            'subject_kind' => $alert->subjectKind,
            'count' => $alert->count,
            'window_minutes' => $alert->windowMinutes,
            'roles' => $alert->roles,
            'entry' => $entry,
            'admin_url' => $adminUrl,
        ]);

        $email = new TemplatedEmail()
            ->to(...$recipients)
            ->subject(EmailSubject::render($this->twig, $this->subject, $context))
            ->htmlTemplate(self::TEMPLATE)
            ->context($context);
        $email->getHeaders()->addTextHeader('X-Message-ID', \sprintf('%s-%s', self::MESSAGE_ID_PREFIX, TokenGenerator::generateToken()));

        return $email;
    }
}
