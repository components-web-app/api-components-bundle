<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Utility;

use Symfony\Component\HttpFoundation\HeaderUtils;

final class StoredFileDisposition
{
    public const string CONTENT_SECURITY_POLICY = "sandbox; frame-ancestors 'none'";

    public const array INLINE_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/heic',
        'image/heif',
    ];

    public static function isInline(string $mimeType): bool
    {
        return \in_array(strtolower(trim(explode(';', $mimeType)[0])), self::INLINE_MIME_TYPES, true);
    }

    public static function disposition(string $mimeType, bool $forceDownload): string
    {
        return !$forceDownload && self::isInline($mimeType) ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;
    }
}
