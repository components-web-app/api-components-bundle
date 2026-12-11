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

final readonly class AttributeValueSanitizer implements AttributeSanitizerInterface
{
    private const array PATTERNS = [
        'target' => '/^_(?:blank|self|parent|top)\z/i',
        'type' => '/^[1aAiI]\z/',
        'span' => '/^\d+\z/',
    ];

    /**
     * @return list<string>
     */
    public function getSupportedElements(): array
    {
        return ['a', 'ol', 'col', 'colgroup'];
    }

    /**
     * @return list<string>
     */
    public function getSupportedAttributes(): array
    {
        return array_keys(self::PATTERNS);
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return 1 === preg_match(self::PATTERNS[$attribute], $value) ? $value : null;
    }
}
