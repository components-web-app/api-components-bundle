<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Utility;

final class TextExcerpt
{
    public const int MAX_LENGTH = 60;

    private const string ADDRESS = '~\A(?:[a-z][a-z0-9+.-]*:|[/#?])\S*\z~i';
    private const string UNSHOWN = '~<(script|style)\b.*?</\1\s*>|<!--.*?-->~is';
    private const string INLINE_TAG = '~</?(?:a|abbr|b|code|del|em|i|ins|mark|s|small|span|strong|sub|sup|u)\b[^>]*>~i';
    private const string TAG = '~<[a-z/!?][^>]*>~i';

    public static function of(string $value): ?string
    {
        $text = (string) preg_replace([self::UNSHOWN, self::INLINE_TAG, self::TAG], [' ', '', ' '], $value);
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5)));
        if ('' === $text || 1 === preg_match(self::ADDRESS, $text)) {
            return null;
        }
        if (mb_strlen($text) <= self::MAX_LENGTH) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::MAX_LENGTH);
        $end = mb_strrpos($cut, ' ');

        return rtrim(false === $end ? mb_substr($cut, 0, -1) : mb_substr($cut, 0, $end), ' ,;:') . '…';
    }
}
