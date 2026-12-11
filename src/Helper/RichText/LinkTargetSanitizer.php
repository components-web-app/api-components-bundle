<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\RichText;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

final readonly class LinkTargetSanitizer implements AttributeSanitizerInterface
{
    private const string TARGET = '/^_(?:blank|self|parent|top)\z/i';

    /**
     * @return list<string>
     */
    public function getSupportedElements(): array
    {
        return ['a'];
    }

    /**
     * @return list<string>
     */
    public function getSupportedAttributes(): array
    {
        return ['target', 'rel'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ('target' === $attribute) {
            return 1 === preg_match(self::TARGET, $value) ? $value : null;
        }
        $types = preg_split('/[\t\n\f\r ]+/', $value, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = array_filter($types, static fn (string $type): bool => 'opener' !== strtolower($type));
        if (\count($kept) === \count($types)) {
            return $value;
        }

        return [] === $kept ? null : implode(' ', $kept);
    }
}
