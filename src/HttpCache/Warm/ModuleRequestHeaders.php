<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache\Warm;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ModuleRequestHeaders
{
    public const string ACCEPT = 'application/ld+json,application/json';
    public const string ACCEPT_ENCODING = 'gzip';

    public const string ROUTE = 'route';
    public const string PAGE = 'page';
    public const string LAYOUT = 'layout';
    public const string PAGE_DATA = 'page_data';
    public const string COMPONENT_GROUP = 'component_group';
    public const string COMPONENT_POSITION = 'component_position';
    public const string COMPONENT = 'component';

    private const string NEXT_COMPONENT = '/componentGroups/*/componentPositions/*/component';

    private const array PRELOADS = [
        self::ROUTE => [
            '/page/layout' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
            '/page' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
            '/pageData/page/layout' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
            '/pageData/page' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::PAGE => [
            '/layout' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
            self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::LAYOUT => [
            self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::PAGE_DATA => [
            '/page/layout' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
            '/page' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::COMPONENT_GROUP => [
            '/componentPositions/*/component' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::COMPONENT_POSITION => [
            '/component' . self::NEXT_COMPONENT . self::NEXT_COMPONENT,
        ],
        self::COMPONENT => [
            self::NEXT_COMPONENT,
        ],
    ];

    public static function path(string $path): string
    {
        return (string) preg_replace_callback('/[^\x00-\x7F]+/', static fn (array $match): string => rawurlencode($match[0]), $path);
    }

    public static function preload(?string $type): ?string
    {
        return null === $type ? null : implode(',', self::PRELOADS[$type]);
    }
}
