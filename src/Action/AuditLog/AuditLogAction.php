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

use Cwa\ApiBundle\Helper\AuditLog\AuditLogQuery;
use Cwa\ApiBundle\Helper\AuditLog\AuditLogReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class AuditLogAction
{
    public const string ROUTE = 'api_components_audit_log';
    public const string PATH = '/_/audit_log_entries';
    private const int MAX_PAGE = 999999;

    public function __construct(
        private AuditLogRequests $requests,
        private AuditLogQuery $query,
        private AuditLogReader $reader,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        return $this->requests->answer(function () use ($request): array {
            $query = $request->query->all();
            $page = AuditLogQuery::integer($query, 'page', 1, self::MAX_PAGE);
            $result = $this->reader->list($this->query->filters($query), $page);

            return [
                '@id' => $this->urlGenerator->generate(self::ROUTE),
                '@type' => 'AuditLog',
                'totalItems' => $result['totalItems'],
                'itemsPerPage' => AuditLogReader::PER_PAGE,
                'page' => $page,
                'entries' => $result['entries'],
            ];
        });
    }
}
