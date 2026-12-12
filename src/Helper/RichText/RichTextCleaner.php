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

use Silverback\ApiComponentsBundle\Exception\RichTextRefusedException;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\LinkTargetAttributeSanitizer;
use Uri\WhatWg\Url;

final readonly class RichTextCleaner
{
    public const int MAX_MARKUP_LENGTH = 500_000;
    public const int MAX_NESTING = 200;

    private const array ELEMENTS = [
        'a' => ['href', 'target', 'rel'],
        'abbr' => [],
        'address' => [],
        'b' => [],
        'blockquote' => [],
        'br' => [],
        'caption' => [],
        'cite' => [],
        'code' => [],
        'col' => ['span'],
        'colgroup' => ['span'],
        'dd' => [],
        'del' => [],
        'div' => [],
        'dl' => [],
        'dt' => [],
        'em' => [],
        'figcaption' => [],
        'figure' => [],
        'h1' => ['id'],
        'h2' => ['id'],
        'h3' => ['id'],
        'h4' => ['id'],
        'h5' => ['id'],
        'h6' => ['id'],
        'hr' => [],
        'i' => [],
        'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'ins' => [],
        'li' => [],
        'mark' => [],
        'ol' => ['start', 'type'],
        'p' => [],
        'pre' => [],
        's' => [],
        'section' => [],
        'small' => [],
        'span' => [],
        'strong' => [],
        'sub' => [],
        'sup' => [],
        'table' => [],
        'tbody' => [],
        'td' => ['colspan', 'rowspan'],
        'tfoot' => [],
        'th' => ['colspan', 'rowspan', 'scope'],
        'thead' => [],
        'tr' => [],
        'u' => [],
        'ul' => [],
    ];

    private const array UNWRAPPED = ['article', 'aside', 'big', 'button', 'center', 'details', 'dfn', 'fieldset', 'font', 'footer', 'form', 'header', 'kbd', 'label', 'legend', 'main', 'nav', 'q', 'samp', 'strike', 'summary', 'time', 'tt', 'var'];

    private const array READABLE_CHARACTERS = ['&#43;' => '+', '&#61;' => '=', '&#64;' => '@', '&#039;' => "'"];

    private const string RELATIVE_HOST = 'relative.invalid';

    private const string DATA_IMAGE = '~^data:image/(?:png|jpeg|gif|webp|avif);base64,[A-Za-z0-9+/]+={0,2}\z~';

    private HtmlSanitizerInterface $sanitizer;

    /**
     * @var list<string>
     */
    private array $imageHosts;

    /**
     * @param array<?string> $imageHosts
     */
    public function __construct(array $imageHosts = [])
    {
        $this->imageHosts = array_values(array_filter(array_map(self::normaliseHost(...), $imageHosts)));
        $config = (new HtmlSanitizerConfig())
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowRelativeLinks()
            ->allowMediaSchemes(['http', 'https', 'data'])
            ->allowRelativeMedias()
            ->withMaxInputLength(self::MAX_MARKUP_LENGTH)
            ->withAttributeSanitizer(new HeadingIdSanitizer())
            ->withAttributeSanitizer(new AttributeValueSanitizer());
        foreach ($config->getAttributeSanitizers() as $attributeSanitizer) {
            if ($attributeSanitizer instanceof LinkTargetAttributeSanitizer) {
                $config = $config->withoutAttributeSanitizer($attributeSanitizer);
            }
        }
        foreach (self::ELEMENTS as $element => $attributes) {
            $config = $config->allowElement($element, ['class', 'title', 'lang', 'dir', ...$attributes]);
        }
        foreach (self::UNWRAPPED as $element) {
            $config = $config->blockElement($element);
        }
        $this->sanitizer = new HtmlSanitizer($config);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function clean(array $values, string $path = '', bool $anyImageHost = false): CleanedInput
    {
        $cleaned = [];
        $changed = [];
        foreach ($values as $key => $value) {
            $valuePath = '' === $path ? (string) $key : $path . '.' . $key;
            if ($this->cleanString((string) $key, $valuePath, $anyImageHost) !== (string) $key) {
                throw new RichTextRefusedException($valuePath, 'a key cannot contain markup.');
            }
            if (\is_array($value) || $value instanceof \stdClass) {
                $nested = $this->clean((array) $value, $valuePath, $anyImageHost);
                $cleaned[$key] = \is_array($value) ? $nested->values : (object) $nested->values;
                array_push($changed, ...$nested->changed);
                continue;
            }
            $cleaned[$key] = \is_string($value) ? $this->cleanString($value, $valuePath, $anyImageHost) : $value;
            if (\is_string($value) && (self::endsInsideATag($value) || self::toHtml($value) !== self::toHtml($cleaned[$key]))) {
                $changed[] = $valuePath;
            }
        }

        return new CleanedInput($cleaned, $changed);
    }

    private function cleanString(string $value, string $path, bool $anyImageHost): string
    {
        if (str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')) {
            throw new RichTextRefusedException($path, 'the text contains a null character or is not valid UTF-8.');
        }
        $this->refuseUnsafeUrl($value, $path);
        if (!self::hasMarkup($value)) {
            return $value;
        }
        if (\strlen($value) > self::MAX_MARKUP_LENGTH) {
            throw new RichTextRefusedException($path, \sprintf('text with markup can be %d bytes at most.', self::MAX_MARKUP_LENGTH));
        }
        if (!self::isShallow($value)) {
            throw new RichTextRefusedException($path, \sprintf('markup can be nested %d levels deep at most.', self::MAX_NESTING));
        }

        $cleaned = (string) preg_replace_callback('~<a\b[^>]*>~', static fn (array $matches): string => self::withSafeLinkTypes($matches[0]), $this->sanitizer->sanitize($value));
        $cleaned = (string) preg_replace_callback('~<img\b[^>]*>~', fn (array $matches): string => $this->isAllowedImage($matches[0], $anyImageHost) ? $matches[0] : self::mapAttributes($matches[0], static fn (string $name, string $attribute): string => 'src' === $name ? '' : $attribute), $cleaned);
        $cleaned = strtr($cleaned, self::READABLE_CHARACTERS);
        $this->refuseUnsafeUrl($cleaned, $path);

        return $cleaned;
    }

    public static function normaliseHost(?string $hostOrOrigin): ?string
    {
        $url = Url::parse(str_contains((string) $hostOrOrigin, '://') ? (string) $hostOrOrigin : 'https://' . $hostOrOrigin);

        return null === $url ? null : self::hostOf($url);
    }

    private static function hostOf(Url $url): string
    {
        return $url->getAsciiHost() . (null === $url->getPort() ? '' : ':' . $url->getPort());
    }

    private function isAllowedImage(string $tag, bool $anyHost): bool
    {
        $source = self::parse($tag)->querySelector('img')?->getAttribute('src') ?? '';
        if (str_starts_with($source, 'data:')) {
            return $anyHost && 1 === preg_match(self::DATA_IMAGE, $source);
        }
        foreach (['http', 'https'] as $scheme) {
            $url = Url::parse($source, new Url($scheme . '://' . self::RELATIVE_HOST));
            if (null === $url || !\in_array($url->getScheme(), ['http', 'https'], true) || (!$anyHost && !\in_array(self::hostOf($url), [self::RELATIVE_HOST, ...$this->imageHosts], true))) {
                return false;
            }
        }

        return true;
    }

    private static function withSafeLinkTypes(string $tag): string
    {
        $link = self::parse($tag)->querySelector('a');
        if ('_blank' !== strtolower((string) $link?->getAttribute('target'))) {
            return $tag;
        }
        $rel = $link?->getAttribute('rel');
        $missing = implode(' ', array_diff(['noopener', 'noreferrer'], preg_split('/[\t\n\f\r ]+/', strtolower((string) $rel)) ?: []));
        if ('' === $missing) {
            return $tag;
        }
        if (null === $rel) {
            return substr($tag, 0, -1) . ' rel="' . $missing . '">';
        }

        return self::mapAttributes($tag, static fn (string $name, string $attribute, string $value): string => 'rel' === $name ? ' rel="' . ('' === $value ? '' : $value . ' ') . $missing . '"' : $attribute);
    }

    /**
     * @param \Closure(string, string, string): string $map
     */
    private static function mapAttributes(string $tag, \Closure $map): string
    {
        return (string) preg_replace_callback('/ ([^ =">]+)(?:="([^"]*)")?/', static fn (array $matches): string => $map($matches[1], $matches[0], $matches[2] ?? ''), $tag);
    }

    private function refuseUnsafeUrl(string $value, string $path): void
    {
        $visible = (string) preg_replace('/[\p{C}\p{Z}\s]+/u', '', $value);
        if (1 === preg_match('/^(javascript|vbscript|data):/i', $visible, $matches)) {
            throw new RichTextRefusedException($path, \sprintf('text cannot start with "%s:", because a site may use it as a link and the browser would run it. Reword it if it is a sentence.', strtolower($matches[1])));
        }
    }

    private static function toHtml(string $value): string
    {
        return self::hasMarkup($value) ? self::parse($value)->innerHTML : $value;
    }

    private static function isShallow(string $value): bool
    {
        $body = $node = self::parse($value);
        $depth = 0;
        while (null !== $node) {
            if (null !== $node->firstChild) {
                if (++$depth > self::MAX_NESTING) {
                    return false;
                }
                $node = $node->firstChild;
                continue;
            }
            while ($node !== $body && null === $node?->nextSibling) {
                $node = $node?->parentNode;
                --$depth;
            }
            $node = $node === $body ? null : $node->nextSibling;
        }

        return true;
    }

    private static function parse(string $value): \Dom\Element
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $value, \LIBXML_NOERROR, 'UTF-8');

        return $document->body ?? $document->createElement('body');
    }

    private static function endsInsideATag(string $value): bool
    {
        return 1 === preg_match('~<[a-z/!?][^>]*\z~i', $value);
    }

    private static function hasMarkup(string $value): bool
    {
        return 1 === preg_match('~<[a-z/!?]~i', $value);
    }
}
