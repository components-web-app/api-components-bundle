<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\MessageHandler;

use Silverback\ApiComponentsBundle\Helper\OrphanedResource\OrphanedResourceScanner;
use Silverback\ApiComponentsBundle\Message\ScanOrphanedResourcesMessage;

final class ScanOrphanedResourcesHandler
{
    public function __construct(private readonly OrphanedResourceScanner $scanner)
    {
    }

    public function __invoke(ScanOrphanedResourcesMessage $message): void
    {
        $this->scanner->scan();
    }
}
