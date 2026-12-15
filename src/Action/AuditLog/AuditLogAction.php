<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\AuditLog;

use Silverback\ApiComponentsBundle\Exception\AuditLogQueryException;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogFilters;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLogReader;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class AuditLogAction
{
    public const string ROUTE = 'api_components_audit_log';
    public const string PATH = '/_/audit_log_entries';

    public function __construct(
        private AuditLogReader $reader,
        private AuthorizationCheckerInterface $authorizationChecker,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            throw new AccessDeniedException('Only a user admin can read the audit log.');
        }
        try {
            return $this->list($request);
        } catch (AuditLogQueryException $exception) {
            $response = new JsonResponse(['title' => 'Bad Request', 'status' => 400, 'detail' => $exception->getMessage(), 'parameter' => $exception->parameter], 400, ['Content-Type' => 'application/problem+json']);
            $response->headers->set('Cache-Control', 'private, no-store');

            return $response;
        }
    }

    private function list(Request $request): Response
    {
        $query = $request->query->all();
        $page = self::filter($query, 'page') ?? '1';
        if (1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $page)) {
            throw new AuditLogQueryException('page', 'page must be a positive integer.');
        }
        $event = self::filter($query, 'event');
        if (null !== $event && !\in_array($event, AuditLog::EVENTS, true)) {
            throw new AuditLogQueryException('event', \sprintf('event must be one of %s.', implode(', ', AuditLog::EVENTS)));
        }
        $outcome = self::filter($query, 'outcome');
        if (null !== $outcome && !\in_array($outcome, AuditLog::OUTCOMES, true)) {
            throw new AuditLogQueryException('outcome', \sprintf('outcome must be one of %s.', implode(', ', AuditLog::OUTCOMES)));
        }
        $actor = self::filter($query, 'actor');
        $actorId = null === $actor ? null : ($this->reader->userIdFromIri($actor) ?? throw new AuditLogQueryException('actor', 'actor must be the IRI of a user.'));
        [$after, $before] = self::dates($query['createdAt'] ?? null);
        $result = $this->reader->list(new AuditLogFilters($actorId, $event, self::filter($query, 'target'), $outcome, $after, $before), (int) $page);

        $response = new JsonResponse([
            '@id' => $this->urlGenerator->generate(self::ROUTE),
            '@type' => 'AuditLog',
            'totalItems' => $result['totalItems'],
            'itemsPerPage' => AuditLogReader::PER_PAGE,
            'page' => (int) $page,
            'entries' => $result['entries'],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @return array{?\DateTimeImmutable, ?\DateTimeImmutable}
     */
    private static function dates(mixed $value): array
    {
        if (null === $value || '' === $value) {
            return [null, null];
        }
        if (!\is_array($value) || [] !== array_diff(array_keys($value), ['after', 'before'])) {
            throw new AuditLogQueryException('createdAt', 'createdAt takes only after and before.');
        }

        return [self::date($value, 'after'), self::date($value, 'before')];
    }

    /**
     * @param array<array-key, mixed> $dates
     */
    private static function date(array $dates, string $bound): ?\DateTimeImmutable
    {
        $value = self::filter($dates, $bound, \sprintf('createdAt[%s]', $bound));
        if (null === $value) {
            return null;
        }
        $format = str_contains($value, '.') ? 'Y-m-d\\TH:i:s.uP' : 'Y-m-d\\TH:i:sP';
        $date = 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new AuditLogQueryException(\sprintf('createdAt[%s]', $bound), \sprintf('createdAt[%s] must be an RFC 3339 date and time.', $bound));
        }

        return $date;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function filter(array $values, string $name, ?string $parameter = null): ?string
    {
        $parameter ??= $name;
        $value = $values[$name] ?? null;
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new AuditLogQueryException($parameter, \sprintf('%s must be a single value.', $parameter));
        }

        return $value;
    }
}
