<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\AuditLog\Alert;

use Doctrine\DBAL\Exception as DBALException;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogRecord;
use Silverback\ApiComponentsBundle\Helper\AuditLog\WrittenAuditLogEntry;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final readonly class AuditLogAlerter
{
    public const string FAILED_SIGN_INS = 'failed_sign_ins';
    public const string ADMIN_ROLE_GRANTED = 'admin_role_granted';
    public const string TWO_FACTOR_RESET = 'two_factor_reset';
    public const string IMPERSONATION_STARTED = 'impersonation_started';
    public const array RULES = [self::FAILED_SIGN_INS, self::ADMIN_ROLE_GRANTED, self::TWO_FACTOR_RESET, self::IMPERSONATION_STARTED];
    public const string SUBJECT_TARGET = 'target';
    public const string SUBJECT_NETWORK = 'network';
    public const string KEY_PREFIX = 'audit_log_alert:';
    public const int DEFAULT_THRESHOLD = 10;
    public const int DEFAULT_WINDOW_MINUTES = 15;
    public const int MAX_WINDOW_MINUTES = AttemptCounter::KEEP_SECONDS / 60;
    private const array ADMIN_ROLES = [AdminRoles::SUPER_ADMIN, 'ROLE_ADMIN', AdminRoles::CMS_ADMIN, AdminRoles::USER_ADMIN];

    /**
     * @param array<string, array{enabled?: bool|string, threshold?: int|string, window_minutes?: int|string}> $rules
     */
    public function __construct(
        private AttemptCounter $counter,
        private RoleHierarchyInterface $roleHierarchy,
        private AuditLogAlertMailer $mailer,
        private array $rules = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function alert(WrittenAuditLogEntry $written, array $entry): void
    {
        try {
            $alerts = $this->alerts($written->record);
        } catch (DBALException $exception) {
            $this->logger?->error('The security alerts for the audit log entry {event} could not be counted: {message}', ['event' => $written->record->event, 'message' => $exception->getMessage(), 'exception' => $exception]);

            return;
        }
        foreach ($alerts as $alert) {
            $this->mailer->send($alert, $entry);
        }
    }

    /**
     * @return list<AuditLogAlert>
     */
    private function alerts(AuditLogRecord $record): array
    {
        $rule = match (true) {
            AuditLog::SIGN_IN === $record->event && AuditLog::FAILURE === $record->outcome => self::FAILED_SIGN_INS,
            \in_array($record->event, [AuditLog::USER_ROLES_CHANGED, AuditLog::USER_CREATED], true) => self::ADMIN_ROLE_GRANTED,
            AuditLog::TWO_FACTOR_RESET === $record->event => self::TWO_FACTOR_RESET,
            AuditLog::IMPERSONATION_STARTED === $record->event => self::IMPERSONATION_STARTED,
            default => null,
        };
        if (null === $rule || !$this->isEnabled($rule)) {
            return [];
        }
        $window = $this->setting($rule, 'window_minutes', self::DEFAULT_WINDOW_MINUTES);

        return match ($rule) {
            self::FAILED_SIGN_INS => $this->failedSignIns($record, $window),
            self::ADMIN_ROLE_GRANTED => $this->adminRoleGranted($record, $window),
            self::IMPERSONATION_STARTED => $this->once($rule, $record->actorId . ':' . self::subject($record), $window) ? [new AuditLogAlert($rule, $window)] : [],
            default => $this->once($rule, self::subject($record), $window) ? [new AuditLogAlert($rule, $window)] : [],
        };
    }

    /**
     * @return list<AuditLogAlert>
     */
    private function failedSignIns(AuditLogRecord $record, int $window): array
    {
        $threshold = $this->setting(self::FAILED_SIGN_INS, 'threshold', self::DEFAULT_THRESHOLD);
        $subjects = [self::SUBJECT_TARGET => self::subject($record), self::SUBJECT_NETWORK => null === $record->clientAddress ? null : RequestLimiter::network($record->clientAddress)];
        $alerts = [];
        foreach ($subjects as $kind => $subject) {
            if (null === $subject) {
                continue;
            }
            $limit = $this->counter->consume(self::KEY_PREFIX . self::FAILED_SIGN_INS . ':' . $kind . ':' . $subject, $threshold, $window * 60);
            if ($limit->isAccepted() && 0 === $limit->getRemaining()) {
                $alerts[] = new AuditLogAlert(self::FAILED_SIGN_INS, $window, $kind, $threshold);
            }
        }

        return $alerts;
    }

    /**
     * @return list<AuditLogAlert>
     */
    private function adminRoleGranted(AuditLogRecord $record, int $window): array
    {
        if (null === $record->roles) {
            return [];
        }
        [$before, $after] = $record->roles;
        $reachedBefore = $this->roleHierarchy->getReachableRoleNames($before);
        $granted = array_values(array_filter(
            array_diff($after, $before),
            fn (string $role): bool => [] !== array_diff(array_intersect($this->roleHierarchy->getReachableRoleNames([$role]), self::ADMIN_ROLES), $reachedBefore),
        ));
        if ([] === $granted || !$this->once(self::ADMIN_ROLE_GRANTED, self::subject($record), $window)) {
            return [];
        }

        return [new AuditLogAlert(self::ADMIN_ROLE_GRANTED, $window, roles: $granted)];
    }

    private function once(string $rule, ?string $subject, int $window): bool
    {
        return $this->counter->consume(self::KEY_PREFIX . $rule . ':sent:' . $subject, 1, $window * 60)->isAccepted();
    }

    private function isEnabled(string $rule): bool
    {
        $enabled = $this->rules[$rule]['enabled'] ?? true;

        return true === $enabled || (\is_string($enabled) && filter_var($enabled, \FILTER_VALIDATE_BOOL));
    }

    private function setting(string $rule, string $name, int $default): int
    {
        $value = $this->rules[$rule][$name] ?? $default;

        return \is_int($value) ? $value : (int) $value;
    }

    private static function subject(AuditLogRecord $record): ?string
    {
        return $record->targetIri ?? (null === $record->attemptFingerprint ? null : 'fingerprint:' . $record->attemptFingerprint);
    }
}
