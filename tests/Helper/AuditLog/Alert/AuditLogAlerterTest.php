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

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Factory\AuditLog\AuditLogAlertEmailFactory;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlerter;
use Silverback\ApiComponentsBundle\Helper\AuditLog\Alert\AuditLogAlertMailer;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\AuditLog\WrittenAuditLogEntry;
use Silverback\ApiComponentsBundle\Helper\RefererUrlResolver;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AuditLogAlerterTest extends TestCase
{
    private const string ALICE = '/users/alice';

    /** @var list<TemplatedEmail> */
    private array $sent = [];
    private TestHandler $logs;

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
    }

    public function test_failed_sign_ins_for_one_target_alert_once_when_they_reach_the_threshold(): void
    {
        $alerter = $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['threshold' => 3, 'window_minutes' => 5]]);
        $sent = [];
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: self::ALICE, clientAddress: '192.0.2.' . $attempt)), ['n' => $attempt]);
            $sent[] = \count($this->sent);
        }

        self::assertSame([0, 0, 1, 1], $sent);
        self::assertSame([AuditLogAlerter::FAILED_SIGN_INS, 'target', 3, 5, ['n' => 3]], [$this->context('rule'), $this->context('subject_kind'), $this->context('count'), $this->context('window_minutes'), $this->context('entry')]);
    }

    public function test_an_unknown_username_is_one_target_by_its_fingerprint(): void
    {
        $alerter = $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['threshold' => 2]]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, attemptFingerprint: 'aa')), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, attemptFingerprint: 'bb')), []);
        self::assertSame([], $this->sent);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, attemptFingerprint: 'aa')), []);

        self::assertCount(1, $this->sent);
        self::assertSame([AuditLogAlerter::SUBJECT_TARGET, 15], [$this->context('subject_kind'), $this->context('window_minutes')]);
    }

    public function test_failed_sign_ins_from_one_ipv6_network_alert_whatever_the_target(): void
    {
        $alerter = $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['threshold' => 2]]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: '/users/a', clientAddress: '2001:db8:1:2::1')), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: '/users/b', clientAddress: '2001:db8:1:3::1')), []);
        self::assertSame([], $this->sent);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: '/users/c', clientAddress: '2001:db8:1:2:ffff::9')), []);

        self::assertCount(1, $this->sent);
        self::assertSame(AuditLogAlerter::SUBJECT_NETWORK, $this->context('subject_kind'));
    }

    public function test_one_failure_reaching_both_thresholds_sends_both_alerts(): void
    {
        $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['threshold' => '1']])->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: self::ALICE, clientAddress: '192.0.2.1')), []);

        self::assertSame(['target', 'network'], array_map(static fn (TemplatedEmail $email): mixed => $email->getContext()['subject_kind'], $this->sent));
    }

    public function test_a_failure_with_neither_target_nor_address_and_a_success_count_nothing(): void
    {
        $alerter = $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['threshold' => 1]]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, targetIri: self::ALICE, clientAddress: '192.0.2.1')), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::STEP_UP, AuditLog::FAILURE, targetIri: self::ALICE, clientAddress: '192.0.2.1')), []);

        self::assertSame([], $this->sent);
    }

    public function test_a_disabled_rule_sends_nothing(): void
    {
        $alerter = $this->alerter([AuditLogAlerter::FAILED_SIGN_INS => ['enabled' => false, 'threshold' => 1], AuditLogAlerter::TWO_FACTOR_RESET => ['enabled' => '0']]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::SIGN_IN, AuditLog::FAILURE, targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: self::ALICE)), []);

        self::assertSame([], $this->sent);
    }

    public function test_a_rule_enabled_from_the_environment_sends(): void
    {
        $this->alerter([AuditLogAlerter::TWO_FACTOR_RESET => ['enabled' => 'true', 'window_minutes' => '7']])->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: self::ALICE)), []);

        self::assertSame(7, $this->context('window_minutes'));
    }

    public function test_a_two_factor_reset_alerts_once_a_window_for_each_account(): void
    {
        $alerter = $this->alerter([]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: '/users/bob')), []);

        self::assertCount(2, $this->sent);
        self::assertSame([AuditLogAlerter::TWO_FACTOR_RESET, null, null, []], [$this->context('rule'), $this->context('subject_kind'), $this->context('count'), $this->context('roles')]);
    }

    public function test_an_impersonation_alerts_once_a_window_for_each_user_and_account(): void
    {
        $alerter = $this->alerter([]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_STARTED, actorId: 'admin', targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_STARTED, actorId: 'admin', targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_STARTED, actorId: 'other_admin', targetIri: self::ALICE)), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_STARTED, actorId: 'admin', targetIri: '/users/bob')), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_ENDED, actorId: 'admin', targetIri: '/users/carol')), []);
        $this->alerter([AuditLogAlerter::IMPERSONATION_STARTED => ['enabled' => false]])->alert(self::entry(new AuditLogRecord(AuditLog::IMPERSONATION_STARTED, actorId: 'admin', targetIri: '/users/dave')), []);

        self::assertCount(3, $this->sent);
        self::assertSame([AuditLogAlerter::IMPERSONATION_STARTED, 15], [$this->context('rule'), $this->context('window_minutes')]);
    }

    public function test_a_role_reaching_a_new_admin_role_names_the_roles_given(): void
    {
        $this->alerter([])->alert(self::entry(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, targetIri: self::ALICE, roles: [['ROLE_EDITOR'], ['ROLE_EDITOR', 'ROLE_SUPER_ADMIN', 'ROLE_TRANSLATOR']])), []);

        self::assertSame([AuditLogAlerter::ADMIN_ROLE_GRANTED, ['ROLE_SUPER_ADMIN']], [$this->context('rule'), $this->context('roles')]);
    }

    public function test_a_user_created_with_an_admin_role_alerts(): void
    {
        $this->alerter([])->alert(self::entry(new AuditLogRecord(AuditLog::USER_CREATED, targetIri: self::ALICE, roles: [[], [AdminRoles::CMS_ADMIN]])), []);

        self::assertSame([AdminRoles::CMS_ADMIN], $this->context('roles'));
    }

    public function test_a_role_reaching_only_admin_roles_already_reached_sends_nothing(): void
    {
        $alerter = $this->alerter([]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, targetIri: self::ALICE, roles: [['ROLE_ADMIN'], ['ROLE_ADMIN', AdminRoles::CMS_ADMIN]])), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, targetIri: self::ALICE, roles: [[AdminRoles::CMS_ADMIN], []])), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_CREATED, targetIri: self::ALICE, roles: [[], ['ROLE_USER']])), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_CREATED, targetIri: self::ALICE)), []);

        self::assertSame([], $this->sent);
    }

    public function test_a_second_admin_grant_to_one_account_in_the_window_sends_nothing_more(): void
    {
        $alerter = $this->alerter([]);

        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, targetIri: self::ALICE, roles: [[], [AdminRoles::CMS_ADMIN]])), []);
        $alerter->alert(self::entry(new AuditLogRecord(AuditLog::USER_ROLES_CHANGED, targetIri: self::ALICE, roles: [[AdminRoles::CMS_ADMIN], [AdminRoles::SUPER_ADMIN]])), []);

        self::assertCount(1, $this->sent);
    }

    public function test_events_with_no_rule_send_nothing(): void
    {
        $this->alerter([])->alert(self::entry(new AuditLogRecord(AuditLog::PASSWORD_CHANGED, targetIri: self::ALICE)), []);

        self::assertSame([], $this->sent);
    }

    public function test_a_counter_that_cannot_be_read_is_logged_and_sends_nothing(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../../../src/Entity/Security'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new \Silverback\ApiComponentsBundle\Tests\Doctrine\Repository\ServiceRepositoryFactory());
        $entityManager = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration), $configuration);
        $counter = new AttemptCounter(AttemptCounterDatabase::store($entityManager), new NativeClock());

        $this->alerter([], $counter)->alert(self::entry(new AuditLogRecord(AuditLog::TWO_FACTOR_RESET, targetIri: self::ALICE)), []);

        self::assertSame([], $this->sent);
        self::assertTrue($this->logs->hasErrorThatContains('The security alerts for the audit log entry {event} could not be counted'));
        self::assertSame(AuditLog::TWO_FACTOR_RESET, $this->logs->getRecords()[0]->context['event']);
    }

    private function context(string $key): mixed
    {
        return $this->sent[array_key_last($this->sent)]->getContext()[$key];
    }

    private static function entry(AuditLogRecord $record): WrittenAuditLogEntry
    {
        return new WrittenAuditLogEntry('id', new \DateTimeImmutable(), $record, false);
    }

    /**
     * @param array<string, array<string, mixed>> $rules
     */
    private function alerter(array $rules, ?AttemptCounter $counter = null): AuditLogAlerter
    {
        $sent = &$this->sent;
        $transport = new class($sent) implements MailerInterface {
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
        $roleHierarchy = new RoleHierarchy(AdminRoles::HIERARCHY);
        $mailer = new AuditLogAlertMailer($transport, new AuditLogAlertEmailFactory(new Environment(new ArrayLoader())), new RefererUrlResolver(new RequestStack()), $this->createStub(UserRepositoryInterface::class), $roleHierarchy, ['ops@example.com']);

        return new AuditLogAlerter($counter ?? AttemptCounterDatabase::inMemoryCounter(), $roleHierarchy, $mailer, $rules, new Logger('test', [$this->logs]));
    }
}
