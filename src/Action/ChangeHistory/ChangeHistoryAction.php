<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\ChangeHistory;

use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryAccess;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\ChangeHistoryRestore;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

final readonly class ChangeHistoryAction
{
    private const array JSON_TYPES = ['json', 'jsonld'];

    public function __construct(
        private ChangeHistoryAccess $access,
        private ChangeHistoryRestore $restore,
    ) {
    }

    public function preview(Request $request, string $id): Response
    {
        $this->access->assertGranted();

        return $this->restore->preview($id);
    }

    public function restore(Request $request, string $id): Response
    {
        $this->access->assertGranted();
        if (!\in_array($request->getContentTypeFormat(), self::JSON_TYPES, true)) {
            throw new UnsupportedMediaTypeHttpException('Send the restore as JSON.');
        }

        return $this->restore->restore($id);
    }
}
