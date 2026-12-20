<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Repository;

use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Repository\Core\AbstractPageDataRepository;
use Cwa\ApiBundle\Repository\Core\PageRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementUpdatePageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithRoute;
use Cwa\ApiBundle\Tests\Helper\HealthCheck\Content\ContentHealthDatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(PageRepository::class)]
#[CoversClass(AbstractPageDataRepository::class)]
final class PageDataTemplatesTest extends ContentHealthDatabaseTestCase
{
    public function test_the_templates_of_a_type_are_those_its_entries_use_or_that_show_its_properties(): void
    {
        $byPosition = $this->template('b-position');
        $group = new ComponentGroup();
        $group->reference = 'group';
        $group->location = 'primary';
        $byPosition->addComponentGroup($this->persist($group));
        foreach ([AnnouncementPageData::class, AnnouncementPageData::class] as $sortValue => $class) {
            $position = new ComponentPosition();
            $position->componentGroup = $group;
            $position->pageDataClass = $class;
            $position->pageDataProperty = 'text';
            $position->sortValue = $sortValue;
            $this->persist($position);
        }
        $used = $this->template('a-used');
        $this->entry(new AnnouncementPageData(), $used);
        $this->entry(new AnnouncementPageData(), $used);
        $this->entry(new AnnouncementPageData(), $this->template('not-a-template', false));
        $this->entry(new AnnouncementUpdatePageData(), $update = $this->template('of-a-subclass'));
        $this->template('unrelated');
        $this->entityManager->flush();

        $repository = new PageRepository($this->registry);

        self::assertSame([$used, $byPosition], $repository->findTemplatesOf(AnnouncementPageData::class));
        self::assertSame([$update], $repository->findTemplatesOf(AnnouncementUpdatePageData::class));
        self::assertSame([], $repository->findTemplatesOf(PageDataWithRoute::class));
    }

    public function test_the_latest_entry_of_exactly_the_type_is_referenced(): void
    {
        $template = $this->template('template');
        $this->entry(new AnnouncementPageData(), $template, '2026-01-01');
        $latest = $this->entry(new AnnouncementPageData(), $template, '2026-01-03');
        $this->entry(new AnnouncementPageData(), $template, '2026-01-02');
        $this->entry(new AnnouncementUpdatePageData(), $template, '2026-01-04');
        $this->entityManager->flush();
        $repository = new AbstractPageDataRepository($this->registry);

        self::assertSame($latest, $repository->findLatestReferenceTo(AnnouncementPageData::class));
        self::assertNull($repository->findLatestReferenceTo(PageDataWithRoute::class));
    }

    private function template(string $reference, bool $isTemplate = true): Page
    {
        $page = new Page();
        $page->reference = $reference;
        $page->isTemplate = $isTemplate;

        return $this->persist($page);
    }

    private function entry(AbstractPageData $entry, Page $template, string $createdAt = '2026-01-01'): AbstractPageData
    {
        $entry->page = $template;
        $this->persist($entry);
        $this->entityManager->getClassMetadata($entry::class)->setFieldValue($entry, 'createdAt', new \DateTimeImmutable($createdAt));

        return $entry;
    }
}
