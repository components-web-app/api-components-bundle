<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\AuditLog\Alert;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Exception\MailerTransportException;
use Silverback\ApiComponentsBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlert;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AuditLogAlertMailerTest extends TestCase
{
    private const array ENTRY = ['event' => 'two_factor_reset', 'target' => ['@id' => '/users/1', 'type' => 'User', 'label' => 'dave']];

    private TestHandler $logs;
    /** @var list<TemplatedEmail> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
    }

    public function test_with_no_recipients_configured_every_enabled_user_reaching_user_admin_is_sent_the_alert(): void
    {
        $states = [
            ['id' => 1, 'roles' => [AdminRoles::USER_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => 'users@example.com'],
            ['id' => 2, 'roles' => [AdminRoles::SUPER_ADMIN], 'enabled' => true, 'emailAddressVerified' => false, 'emailAddress' => 'super@example.com'],
            ['id' => 3, 'roles' => [AdminRoles::CMS_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => 'cms@example.com'],
            ['id' => 4, 'roles' => [AdminRoles::USER_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => null],
            ['id' => 5, 'roles' => [AdminRoles::USER_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => ''],
            ['id' => 6, 'roles' => [AdminRoles::USER_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => 'not an address'],
        ];

        foreach ([null, '', ' , ', [], [' ']] as $recipients) {
            $this->sent = [];
            self::assertTrue($this->mailer($recipients, $states)->send(self::alert(), self::ENTRY));
            self::assertSame(['users@example.com', 'super@example.com'], self::addresses($this->sent[0]));
        }
        self::assertTrue($this->logs->hasWarningThatContains('A user admin is not sent security alerts: `not an address` is not a valid email address'));
    }

    public function test_nothing_is_sent_when_there_is_no_user_admin(): void
    {
        self::assertFalse($this->mailer(null, [])->send(self::alert(), self::ENTRY));
        self::assertSame([], $this->sent);
    }

    public function test_configured_recipients_replace_the_user_admins_and_may_be_one_string(): void
    {
        $states = [['id' => 1, 'roles' => [AdminRoles::USER_ADMIN], 'enabled' => true, 'emailAddressVerified' => true, 'emailAddress' => 'users@example.com']];

        self::assertTrue($this->mailer(' "Security, Team" <security@example.com>, ops@example.com ,', $states)->send(self::alert(), self::ENTRY));

        self::assertSame(['security@example.com', 'ops@example.com'], self::addresses($this->sent[0]));
        self::assertSame('Security, Team', $this->sent[0]->getTo()[0]->getName());
    }

    public function test_an_invalid_configured_recipient_sends_nothing_and_is_logged(): void
    {
        self::assertFalse($this->mailer(['ops@example.com', 'nope'], [])->send(self::alert(), self::ENTRY));

        self::assertSame([], $this->sent);
        self::assertTrue($this->logs->hasErrorThatContains('The security alert two_factor_reset was not sent: the recipient `nope` is not a valid email address'));
    }

    public function test_the_email_links_to_the_security_log_on_the_default_origin(): void
    {
        $this->mailer(['ops@example.com'], [], 'https://admin.example.com', 'security-log')->send(self::alert(), self::ENTRY);

        self::assertSame('https://admin.example.com/security-log', $this->sent[0]->getContext()['admin_url']);
    }

    public function test_without_a_default_origin_the_email_has_no_link_and_a_warning_is_logged(): void
    {
        $this->mailer(['ops@example.com'], [], null)->send(self::alert(), self::ENTRY);

        self::assertNull($this->sent[0]->getContext()['admin_url']);
        self::assertTrue($this->logs->hasWarningThatContains('The security alert two_factor_reset is sent without a link to the security log'));
    }

    public function test_a_failed_send_is_logged_and_returns_false(): void
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('Connection refused.'));

        self::assertFalse($this->mailer(['ops@example.com'], [], transport: $mailer)->send(self::alert(), self::ENTRY));

        $record = $this->logs->getRecords()[0];
        self::assertSame([Level::Error, 'The security alert two_factor_reset was not sent: Connection refused.'], [$record->level, $record->message]);
        self::assertInstanceOf(MailerTransportException::class, $record->context['exception']);
    }

    public function test_a_failed_send_with_no_logger_returns_false(): void
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('Connection refused.'));

        self::assertFalse($this->mailer(['ops@example.com'], [], transport: $mailer, logged: false)->send(self::alert(), self::ENTRY));
    }

    public function test_the_email_carries_the_alert_the_entry_and_the_site_context(): void
    {
        $this->mailer(['ops@example.com'], [])->send(new AuditLogAlert(AuditLogAlerter::FAILED_SIGN_INS, 15, 'network', 10, ['ROLE_X']), self::ENTRY);

        $email = $this->sent[0];
        self::assertSame('Security alert on My Site: failed_sign_ins', $email->getSubject());
        self::assertSame(AuditLogAlertEmailFactory::TEMPLATE, $email->getHtmlTemplate());
        self::assertSame([
            'website_name' => 'My Site',
            'rule' => AuditLogAlerter::FAILED_SIGN_INS,
            'subject_kind' => 'network',
            'count' => 10,
            'window_minutes' => 15,
            'roles' => ['ROLE_X'],
            'entry' => self::ENTRY,
            'admin_url' => 'https://admin.example.com/_cwa/settings#security',
        ], $email->getContext());
        self::assertMatchesRegularExpression('/\Asal-\S+\z/', (string) $email->getHeaders()->get('X-Message-ID')?->getBodyAsString());
    }

    private static function alert(): AuditLogAlert
    {
        return new AuditLogAlert(AuditLogAlerter::TWO_FACTOR_RESET, 15);
    }

    /**
     * @return list<string>
     */
    private static function addresses(TemplatedEmail $email): array
    {
        return array_map(static fn (Address $address): string => $address->getAddress(), $email->getTo());
    }

    /**
     * @param list<string>|string|null   $recipients
     * @param list<array<string, mixed>> $states
     */
    private function mailer(array|string|null $recipients, array $states, ?string $origin = 'https://admin.example.com', string $path = AuditLogAlertMailer::DEFAULT_ADMIN_PAGE_PATH, ?MailerInterface $transport = null, bool $logged = true): AuditLogAlertMailer
    {
        $sent = &$this->sent;
        $transport ??= new class($sent) implements MailerInterface {
            /** @param list<TemplatedEmail> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                \assert($message instanceof TemplatedEmail);
                $this->sent[] = $message;
            }
        };
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findEnabledAccountStates')->willReturn($states);

        return new AuditLogAlertMailer(
            $transport,
            new AuditLogAlertEmailFactory(new Environment(new ArrayLoader()), 'Security alert on {{ website_name }}: {{ rule }}', ['website_name' => 'My Site']),
            new RefererUrlResolver(new RequestStack(), [], $origin),
            $users,
            new RoleHierarchy(AdminRoles::HIERARCHY),
            $recipients,
            $path,
            $logged ? new Logger('test', [$this->logs]) : null,
        );
    }
}
