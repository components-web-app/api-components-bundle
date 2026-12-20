<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\AuditLog;

use Cwa\ApiBundle\Helper\AuditLog\AuditLog;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogCsv;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogQuery;
use Cwa\ApiBundle\Helper\Privacy\PrivacyStepUp;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuditLogExportAction
{
    public const string ROUTE = 'api_components_audit_log_export';
    public const string PATH = '/_/audit_log_entries/export';
    public const string TRUNCATED_HEADER = 'X-CWA-Export-Truncated';

    public function __construct(
        private AuditLogRequests $requests,
        private AccountRequests $accounts,
        private AuditLogQuery $query,
        private PrivacyStepUp $stepUp,
        private AuditLogCsv $csv,
        private AuditLog $auditLog,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        return $this->requests->answer(function () use ($request): Response {
            $caller = $this->accounts->signedInUser();
            if (null === $caller) {
                return ProblemResponses::unauthorized('Sign in to export the security log.');
            }
            $filters = $this->query->filters($request->query->all());
            $refusal = $this->stepUp->refusal($caller, $request);
            if (null !== $refusal) {
                return $refusal;
            }
            $file = $this->csv->create($filters);
            $this->auditLog->record(AuditLog::AUDIT_LOG_EXPORTED, targetType: 'AuditLog', targetLabel: (string) $file->count);

            $response = new Response($file->content, 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('security-log-%s.csv', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'))),
            ]);
            if ($file->isTruncated) {
                $response->headers->set(self::TRUNCATED_HEADER, 'true');
            }

            return $response;
        });
    }
}
