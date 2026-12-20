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

use Cwa\ApiBundle\Helper\AuditLog\AuditLogCounter;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class AuditLogCountsAction
{
    public const string ROUTE = 'api_components_audit_log_counts';
    public const string PATH = '/_/audit_log_entries/counts';

    public function __construct(
        private AuditLogRequests $requests,
        private AuditLogQuery $query,
        private AuditLogCounter $counter,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        return $this->requests->answer(function () use ($request): array {
            $query = $request->query->all();
            $buckets = AuditLogQuery::integer($query, 'buckets', AuditLogCounter::DEFAULT_BUCKETS, AuditLogCounter::MAX_BUCKETS);

            return ['@id' => $this->urlGenerator->generate(self::ROUTE), '@type' => 'AuditLogCounts'] + $this->counter->count($this->query->filters($query), $buckets);
        });
    }
}
