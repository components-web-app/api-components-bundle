<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\ChangeHistory;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryLimits;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReader;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryReaderInterface;
use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ChangeHistoryAction
{
    private const array JSON_TYPES = ['json', 'jsonld'];

    public function __construct(
        private ChangeHistoryReaderInterface $reader,
        private ChangeHistoryRestore $restore,
        private PublishableStatusChecker $publishableStatusChecker,
        private TokenStorageInterface $tokenStorage,
        private UrlGeneratorInterface $urlGenerator,
        private mixed $maxAgeDays,
    ) {
    }

    public function list(Request $request): Response
    {
        $this->assertGranted();
        $query = $request->query;
        $page = $query->getString('page', '1');
        $kind = self::filter($query->get('kind'));
        if (1 !== preg_match('/\A[1-9][0-9]{0,5}\z/', $page)) {
            throw new BadRequestHttpException('page must be a positive integer.');
        }
        if (null !== $kind && !\in_array($kind, ChangeHistoryReader::KINDS, true)) {
            throw new BadRequestHttpException(\sprintf('kind must be one of %s.', implode(', ', ChangeHistoryReader::KINDS)));
        }
        $values = self::filter($query->all()['values'] ?? null);
        if (!\in_array($values, [null, 'true', 'false'], true)) {
            throw new BadRequestHttpException('values must be true or false.');
        }
        [$after, $before] = self::dates($query->all()['createdAt'] ?? null);
        $result = $this->reader->list(self::filter($query->get('resource')), self::filter($query->get('user')), $kind, (int) $page, self::filter($query->all()['q'] ?? null), $after, $before);

        return self::private(new JsonResponse([
            '@id' => $this->urlGenerator->generate(ChangeHistoryRouteLoader::LIST),
            '@type' => 'ChangeHistory',
            'totalItems' => $result['totalItems'],
            'itemsPerPage' => ChangeHistoryReader::PER_PAGE,
            'page' => (int) $page,
            'maxAgeDays' => (new ChangeHistoryLimits($this->maxAgeDays, ChangeHistoryLimits::DEFAULT_ENTRIES))->maxAgeDays,
            'entries' => 'false' === $values ? array_map(self::withoutValues(...), $result['entries']) : $result['entries'],
        ]));
    }

    public function read(Request $request, string $id): Response
    {
        $this->assertGranted();

        return self::private(new JsonResponse($this->reader->find($id) ?? throw new NotFoundHttpException('There is no such change.')));
    }

    public function preview(Request $request, string $id): Response
    {
        $this->assertGranted();

        return $this->restore->preview($id, self::isBefore($request));
    }

    public function restore(Request $request, string $id): Response
    {
        $this->assertGranted();
        if (!\in_array($request->getContentTypeFormat(), self::JSON_TYPES, true)) {
            throw new UnsupportedMediaTypeHttpException('Send the restore as JSON.');
        }

        return $this->restore->restore($id, self::isBefore($request));
    }

    private static function isBefore(Request $request): bool
    {
        $version = $request->query->all()['version'] ?? ChangeHistoryRestore::AFTER;
        if (!\in_array($version, [ChangeHistoryRestore::AFTER, ChangeHistoryRestore::BEFORE], true)) {
            throw new BadRequestHttpException('version must be after or before.');
        }

        return ChangeHistoryRestore::BEFORE === $version;
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private static function withoutValues(array $entry): array
    {
        $fields = array_keys((array) $entry['before'] + (array) $entry['after']);
        sort($fields);
        unset($entry['before'], $entry['after']);

        return $entry + ['fields' => $fields];
    }

    private function assertGranted(): void
    {
        if (null === $this->tokenStorage->getToken() || !$this->publishableStatusChecker->isGranted(Page::class)) {
            throw new AccessDeniedException('Only an account that can edit drafts can read and restore the change history.');
        }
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
            throw new BadRequestHttpException('createdAt takes only after and before.');
        }

        return [self::date($value, 'after'), self::date($value, 'before')];
    }

    /**
     * @param array<array-key, mixed> $dates
     */
    private static function date(array $dates, string $bound): ?\DateTimeImmutable
    {
        $value = self::filter($dates[$bound] ?? null);
        if (null === $value) {
            return null;
        }
        $format = str_contains($value, '.') ? 'Y-m-d\\TH:i:s.uP' : 'Y-m-d\\TH:i:sP';
        $date = 1 === preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $value) ? \DateTimeImmutable::createFromFormat('!' . $format, $value) : false;
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $date || (false !== $errors && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new BadRequestHttpException(\sprintf('createdAt[%s] must be an RFC 3339 date and time.', $bound));
        }

        return $date;
    }

    private static function filter(mixed $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!\is_string($value)) {
            throw new BadRequestHttpException('A filter must be a single value.');
        }

        return $value;
    }

    private static function private(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
