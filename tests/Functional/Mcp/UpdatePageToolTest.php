<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mcp;

use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class UpdatePageToolTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use McpTrait;
    use SiteTrait;

    private const string REFUSED = 'Visitors can see this page, now or on a scheduled date.';

    public static function hiddenPlaces(): iterable
    {
        foreach (['a page' => Page::class, 'page data' => AnnouncementPageData::class] as $name => $class) {
            yield $name . ' with no route' => [$class, false];
            yield $name . ' on a draft route' => [$class, true];
        }
    }

    /**
     * @param class-string<AbstractPage> $class
     */
    #[DataProvider('hiddenPlaces')]
    public function test_the_title_and_meta_description_of_a_hidden_page_are_changed_and_nothing_else(string $class, bool $hasRoute): void
    {
        $client = self::createMcpClient();
        $iri = self::createSubject($class, $hasRoute);
        self::loginToMcp($client);
        $before = self::requestJsonLd($client, 'GET', $iri)->toArray();

        $retitled = self::callToolSuccessfully($client, 'update_page', ['iri' => $iri, 'title' => 'Hampers']);
        self::assertSame([$iri, 'Hampers', 'Old description'], [$retitled['@id'], $retitled['title'], $retitled['metaDescription']]);
        $described = self::callToolSuccessfully($client, 'update_page', ['iri' => $iri, 'metaDescription' => 'New description']);
        self::assertSame(['Hampers', 'New description'], [$described['title'], $described['metaDescription']]);

        $after = self::requestJsonLd($client, 'GET', $iri)->toArray();
        $changed = array_flip(['title', 'metaDescription', 'modifiedAt', '_metadata']);
        self::assertSame(array_diff_key($before, $changed), array_diff_key($after, $changed));
        self::assertSame($hasRoute ? 1 : 0, self::countEntities(Route::class));
        self::assertSame($hasRoute ? [null] : [], array_map(static fn (Route $route): ?\DateTimeImmutable => $route->getLiveAt(), self::getEntityManager()->getRepository(Route::class)->findAll()));
        self::assertSame(['update'], array_map(static fn (ChangeHistoryEntry $entry): string => $entry->kind, self::getEntityManager()->getRepository(ChangeHistoryEntry::class)->findBy(['resourceIri' => $iri, 'kind' => 'update'])));
    }

    public function test_a_field_of_page_data_is_changed_and_its_markup_is_cleaned(): void
    {
        $client = self::createMcpClient();
        $iri = self::createSubject(AnnouncementPageData::class, true);
        self::loginToMcp($client);

        $message = self::callTool($client, 'update_page', ['iri' => $iri, 'fields' => ['strapline' => '<p onclick="a()">From London</p>']]);

        self::assertFalse($message['result']['isError'], json_encode($message));
        self::assertSame('<p>From London</p>', self::findByIri($iri)->strapline);
        self::assertStringContainsString('fields.strapline', $message['result']['content'][1]['text']);
    }

    public static function publicPlaces(): iterable
    {
        foreach (['a page' => Page::class, 'page data' => AnnouncementPageData::class] as $name => $class) {
            yield $name . ' on a live route' => [$class, '-1 day', null, false];
            yield $name . ' on a scheduled route' => [$class, '+1 day', null, false];
            yield $name . ' on a route that has ended' => [$class, '-2 days', '-1 day', false];
            yield $name . ' reachable without a route' => [$class, null, null, true];
        }
    }

    /**
     * @param class-string<AbstractPage> $class
     */
    #[DataProvider('publicPlaces')]
    public function test_a_page_visitors_can_see_now_or_on_a_date_is_refused(string $class, ?string $liveAt, ?string $liveUntil, bool $reachableWithoutRoute): void
    {
        $client = self::createMcpClient();
        $iri = self::createSubject($class, null !== $liveAt, $liveAt, $liveUntil, $reachableWithoutRoute);
        self::loginToMcp($client);

        self::assertToolRefuses(self::REFUSED, $client, 'update_page', ['iri' => $iri, 'title' => 'Hampers']);

        self::assertSame('Old title', self::findByIri($iri)->getTitle());
    }

    public function test_a_page_with_no_route_is_refused_while_a_page_below_it_is_live(): void
    {
        $client = self::createMcpClient();
        $parent = self::newPage('parent')->setTitle('Old title');
        $child = self::newPage('child')->setParentPage($parent);
        $route = self::newRoute('/child')->setPage($child);
        self::persistAndFlush($parent, $child, $route);
        self::loginToMcp($client);

        self::assertToolRefuses(self::REFUSED, $client, 'update_page', ['iri' => self::iriOf($parent), 'title' => 'Hampers']);
    }

    public static function refusedChanges(): iterable
    {
        yield 'nothing to change' => [[], 'Send a title, a metaDescription or fields to change.'];
        yield 'a title that is too long' => [['title' => str_repeat('a', 256)], 'title: '];
        yield 'the route' => [['fields' => ['route' => null]], 'These fields cannot be set: route.'];
        yield 'the template' => [['fields' => ['page' => '/_/pages/1']], 'These fields cannot be set: page.'];
        yield 'the parent' => [['fields' => ['parentPage' => null]], 'These fields cannot be set: parentPage.'];
        yield 'public without a route' => [['fields' => ['isReachableWithoutRoute' => true]], 'These fields cannot be set: isReachableWithoutRoute.'];
        yield 'a component property' => [['fields' => ['text' => null]], 'A component property is filled with add_component, pageData and property.'];
        yield 'a title among the fields' => [['fields' => ['title' => 'A']], 'These fields cannot be set: title.'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('refusedChanges')]
    public function test_a_refused_change_changes_nothing(array $arguments, string $message): void
    {
        $client = self::createMcpClient();
        $iri = self::createSubject(AnnouncementPageData::class, true);
        self::loginToMcp($client);

        self::assertToolRefuses($message, $client, 'update_page', ['iri' => $iri, ...$arguments]);

        $stored = self::findByIri($iri);
        self::assertSame(['Old title', 'Old description', false], [$stored->getTitle(), $stored->getMetaDescription(), $stored->isReachableWithoutRoute]);
        self::assertNotNull($stored->getRoute());
    }

    public function test_a_page_takes_a_title_and_a_meta_description_only(): void
    {
        $client = self::createMcpClient();
        $iri = self::createSubject(Page::class, true);
        self::loginToMcp($client);

        foreach (['layout' => null, 'isTemplate' => true, 'reference' => 'other', 'uiComponent' => 'Other'] as $field => $value) {
            self::assertToolRefuses('A page has no fields of its own. Send a title or a metaDescription.', $client, 'update_page', ['iri' => $iri, 'fields' => [$field => $value]]);
        }

        self::assertToolRefuses('is not the @id of an existing Page or PageData', $client, 'update_page', ['iri' => self::iriOf(self::createLayout('other')), 'title' => 'Hampers']);
    }

    /**
     * @param class-string<AbstractPage> $class
     */
    private static function createSubject(string $class, bool $hasRoute, ?string $liveAt = null, ?string $liveUntil = null, bool $reachableWithoutRoute = false): string
    {
        if (Page::class === $class) {
            $subject = self::newPage('subject');
            $subject->uiComponent = 'CwaPagePrimary';
            $subject->layout = $template = self::newLayout('main', 'CwaLayoutMain');
        } else {
            $subject = new AnnouncementPageData();
            $subject->page = $template = self::newPage('template', true);
        }
        $subject->setTitle('Old title')->setMetaDescription('Old description');
        $subject->isReachableWithoutRoute = $reachableWithoutRoute;
        $route = null;
        if ($hasRoute) {
            $route = self::newRoute('/announcements/subject');
            $subject instanceof Page ? $route->setPage($subject) : $route->setPageData($subject);
            $route->setLiveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt));
            $route->setLiveUntil(null === $liveUntil ? null : new \DateTimeImmutable($liveUntil));
        }
        self::persistAndFlush(...array_filter([$template, $subject, $route]));

        return self::iriOf($subject);
    }
}
