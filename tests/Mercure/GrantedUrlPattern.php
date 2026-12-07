<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

final readonly class GrantedUrlPattern
{
    private const string TOKENS = '/\\\\(?<escaped>.)|(?<name>:[A-Za-z]\w*)|\((?<group>(?:[^()]|\(\?:[^()]*\))+)\)|\{(?<optional>[^{}]*)\}\?|(?<unsupported>[*+?(){}])|(?<literal>.)/s';

    private const string ROUTE_PATH_DRAFTS = '/_/routes//*\\?draft=1';

    private string $location;
    private ?string $query;

    public function __construct(string $pattern)
    {
        $parts = explode('\\?', $pattern, 2);
        $this->location = str_ends_with($pattern, self::ROUTE_PATH_DRAFTS)
            ? self::toRegularExpression(substr($parts[0], 0, -1), '.*')
            : self::toRegularExpression($parts[0]);
        $this->query = isset($parts[1]) ? self::toRegularExpression($parts[1]) : null;
    }

    public function matches(string $topic): bool
    {
        $parts = explode('?', $topic, 2);

        return 1 === preg_match($this->location, $parts[0]) && $this->allowsQuery($parts[1] ?? '');
    }

    public function allowsQuery(string $query): bool
    {
        return null === $this->query || 1 === preg_match($this->query, $query);
    }

    private static function toRegularExpression(string $pattern, string $ending = ''): string
    {
        $expression = preg_replace_callback(self::TOKENS, static fn (array $token): string => match (true) {
            null !== $token['escaped'] => preg_quote($token['escaped'], '~'),
            null !== $token['name'] => '[^/]+',
            null !== $token['group'] => '(?:' . $token['group'] . ')',
            null !== $token['optional'] => '(?:' . preg_quote($token['optional'], '~') . ')?',
            null !== $token['unsupported'] => throw new \InvalidArgumentException(\sprintf('"%s" is not supported in the URL pattern "%s".', $token['unsupported'], $pattern)),
            default => preg_quote($token['literal'], '~'),
        }, $pattern, flags: \PREG_UNMATCHED_AS_NULL);

        return '~\A' . $expression . $ending . '\z~';
    }
}
