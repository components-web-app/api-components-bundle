<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\Constraints;

use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadProfiles;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraints\File;

#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class UploadedFile extends File
{
    public ?string $profile = null;

    #[HasNamedArguments]
    public function __construct(?string $profile = null, mixed ...$options)
    {
        parent::__construct(...$options);

        $this->profile = $profile;
    }

    public function forProfiles(UploadProfiles $profiles): File
    {
        if (null === $this->profile) {
            return $this;
        }
        $profile = $profiles->get($this->profile);
        $resolved = clone $this;
        if (null === $resolved->maxSize && null !== $profile['max_size']) {
            $resolved->__set('maxSize', $profile['max_size']);
        }
        if ([] === (array) $resolved->mimeTypes) {
            $resolved->mimeTypes = $profile['mime_types'];
        }

        return $resolved;
    }
}
