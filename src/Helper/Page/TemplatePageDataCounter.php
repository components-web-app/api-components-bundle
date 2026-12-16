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

use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Repository\Core\AbstractPageDataRepository;
use Symfony\Contracts\Service\ResetInterface;

final class TemplatePageDataCounter implements ResetInterface
{
    /**
     * @var \WeakMap<Page, int>
     */
    private \WeakMap $counts;

    public function __construct(private readonly AbstractPageDataRepository $repository)
    {
        $this->counts = new \WeakMap();
    }

    /**
     * @param iterable<mixed> $pages
     */
    public function prefetch(iterable $pages): void
    {
        $templates = [];
        foreach ($pages as $page) {
            if ($page instanceof Page && $page->isTemplate && null !== $page->getId() && !isset($this->counts[$page])) {
                $templates[$page->getId()->toString()] = $page;
            }
        }
        if ([] === $templates) {
            return;
        }

        $counts = $this->repository->countByTemplate($templates);
        foreach ($templates as $id => $page) {
            $this->counts[$page] = $counts[$id] ?? 0;
        }
    }

    public function count(Page $page): int
    {
        $this->prefetch([$page]);

        return $this->counts[$page] ?? 0;
    }

    public function reset(): void
    {
        $this->counts = new \WeakMap();
    }
}
