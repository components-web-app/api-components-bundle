<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Exception;

use ApiPlatform\Metadata\Exception\HttpExceptionInterface;

final class ContributorsClaimRefusedException extends \RuntimeException implements HttpExceptionInterface
{
    public const string REASON = 'contributors_claim_refused';

    public static function because(string $reason): self
    {
        return new self(\sprintf('The contributors claim was refused: %s.', $reason));
    }

    public function getStatusCode(): int
    {
        return 400;
    }

    public function getHeaders(): array
    {
        return [];
    }
}
