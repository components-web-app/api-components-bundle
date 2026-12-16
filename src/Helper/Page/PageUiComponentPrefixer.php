<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Page;

use Silverback\ApiComponentsBundle\Repository\Core\PageRepository;
use Silverback\ApiComponentsBundle\Utility\PageUiComponent;

final class PageUiComponentPrefixer
{
    public function __construct(private readonly PageRepository $pageRepository)
    {
    }

    public function prefix(): int
    {
        $updates = [];
        foreach ($this->pageRepository->iterateStoredUiComponents() as $pageId => $uiComponent) {
            $fullName = PageUiComponent::fullName($uiComponent);
            if ($fullName !== $uiComponent) {
                $updates[$pageId] = $fullName;
            }
        }

        foreach ($updates as $pageId => $fullName) {
            $this->pageRepository->storeUiComponent((string) $pageId, $fullName);
        }

        return \count($updates);
    }
}
