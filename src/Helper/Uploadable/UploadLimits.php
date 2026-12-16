<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Uploadable;

use Silverback\ApiComponentsBundle\Exception\UnknownUploadProfileException;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;

final class UploadLimits
{
    public const string NAME_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /**
     * @param array<string, array{max_size?: int|string|null, mime_types?: list<string>}> $profiles
     */
    public function __construct(
        public readonly int|float|null $imageMaxPixels,
        public readonly int|string|null $imageMaxSize,
        private readonly array $profiles,
    ) {
    }

    /**
     * @return array{max_size: int|string|null, mime_types: list<string>}
     */
    public function profile(string $name): array
    {
        if (!\array_key_exists($name, $this->profiles)) {
            throw new UnknownUploadProfileException(\sprintf('The upload profile "%s" is not configured. Add it under silverback_api_components.uploadable.profiles, or name a configured profile.', $name));
        }

        return [
            'max_size' => $this->profiles[$name]['max_size'] ?? null,
            'mime_types' => $this->profiles[$name]['mime_types'] ?? [],
        ];
    }

    public static function isMaxSize(mixed $value): bool
    {
        if (!\is_int($value) && !\is_string($value)) {
            return false;
        }
        try {
            return (new File(maxSize: $value))->maxSize > 0;
        } catch (ConstraintDefinitionException) {
            return false;
        }
    }
}
