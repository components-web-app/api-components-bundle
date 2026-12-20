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

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\ChangeHistory\Entity\ChangeHistoryEntry;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\BeforeTransactionCallback;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\QueryCountingMiddleware;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithParentTypedComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithRoute;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CollectionTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\UploadsTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class PageDataToolsTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CollectionTrait;
    use McpTrait;
    use MercureTrait;
    use SignInTrait;
    use SiteTrait;
    use UploadsTrait;

    private const string PATH = '/announcements/cheese-hampers';

    public function test_an_entry_is_created_with_a_draft_route_and_filled_with_draft_components_one_call_each(): void
    {
        $client = self::createMcpClient();
        $template = self::createTemplateOf(AnnouncementPageData::class);
        $photo = self::iriOf(self::createUploadable(new DummyUploadableAndPublishable(), ['file' => 'image.svg']));
        self::loginToMcp($client);

        $created = self::callTool($client, 'create_page_data', ['type' => 'AnnouncementPageData', 'title' => 'Cheese hampers', 'path' => self::PATH, 'metaDescription' => 'Hampers', 'fields' => ['strapline' => 'From London']]);
        self::assertFalse($created['result']['isError'], json_encode($created));
        $entry = json_decode($created['result']['content'][0]['text'], true);
        $text = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry['@id'], 'property' => 'text', 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => '<p>Try <a href="/brie">brie</a></p>']]);
        $picture = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry['@id'], 'property' => 'picture', 'type' => 'DummyUploadableAndPublishable', 'copyFiles' => ['file' => ['from' => $photo]]]);

        self::assertSame(['AnnouncementPageData', 'Cheese hampers', 'Hampers', 'From London', $template], [$entry['@type'], $entry['title'], $entry['metaDescription'], $entry['strapline'], $entry['page']]);
        self::assertSame('It is hidden until an admin makes its route live. Its component properties are empty: picture (DummyUploadableAndPublishable), text (DummyPublishableComponent). Fill each one with add_component, pageData and property. Components are drafts, which an admin publishes as well as making the route live.', $created['result']['content'][1]['text']);
        $saved = self::callToolSuccessfully($client, 'get_resource', ['iri' => $entry['@id']]);
        self::assertSame([$text['@id'], $picture['@id']], [$saved['text'], $saved['picture']]);
        self::assertSame([false, false], [$text['_metadata']['publishable']['published'], $picture['_metadata']['publishable']['published']]);
        self::assertSame('<p>Try <a href="/brie">brie</a></p>', $text['reference']);
        self::assertSame(file_get_contents(self::assetPath('image.svg')), self::filesystem()->read(self::storedPathOf(self::findByIri($picture['@id']))));
        self::assertNull(self::routeAt(self::PATH)->getLiveAt());
        self::assertFalse(self::findByIri($entry['@id'])->isReachableWithoutRoute);
        self::assertSame(1, self::countEntities(ComponentPosition::class));
    }

    public function test_nothing_of_a_hidden_entry_reaches_a_visitor_until_its_route_is_live(): void
    {
        $client = self::createMcpClient();
        self::createTemplateOf(PageDataWithParentTypedComponent::class);
        self::loginToMcp($client);
        $entry = self::callToolSuccessfully($client, 'create_page_data', ['type' => 'PageDataWithParentTypedComponent', 'title' => 'Secret cheese', 'path' => '/secret-cheese']);
        $text = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry['@id'], 'property' => 'component', 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Secret text']]);

        foreach (['ecret', substr(strrchr($entry['@id'], '/'), 1), substr(strrchr($text['@id'], '/'), 1)] as $hidden) {
            self::assertNoPublicMercureUpdateContains($hidden);
        }
        self::assertNotEmpty(self::mercureUpdatesFor($entry['@id']));
        $visitor = static::createClient();
        foreach ([[404, '/_/routes//secret-cheese'], [404, '/_/resource_manifest//secret-cheese'], [401, $entry['@id']], [404, $text['@id']]] as [$status, $url]) {
            self::assertSame($status, self::requestJsonLd($visitor, 'GET', $url)->getStatusCode(), $url);
        }
        self::assertStringNotContainsString('ecret', self::requestJsonLd($visitor, 'GET', '/_/routes')->getContent());
        self::assertSame(0, self::requestJsonLd($visitor, 'GET', \dirname($entry['@id']))->toArray()['totalItems']);
    }

    public function test_a_hidden_entry_is_in_no_list_search_or_collection_component_until_an_admin_makes_it_live(): void
    {
        $client = self::createMcpClient();
        self::createTemplateOf(AnnouncementPageData::class);
        self::loginToMcp($client);
        $entry = self::createAnnouncement($client);
        $text = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry['@id'], 'property' => 'text', 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Hampers']]);
        $list = \dirname($entry['@id']);
        $collection = self::iriOf(self::createCollection($list));
        $found = static function (string $url): array {
            $body = self::requestJsonLd(static::createClient(), 'GET', $url)->toArray();

            return array_column(($body['collection'] ?? $body)['member'], '@id');
        };
        $urls = [$list, $list . '?search=hampers', $collection];

        foreach ($urls as $url) {
            self::assertSame([], $found($url), $url);
        }

        $component = self::findByIri($text['@id']);
        $component->setPublishedAt(new \DateTime('-1 minute'));
        self::getEntityManager()->flush();
        self::setRouteLiveAt(self::PATH, new \DateTimeImmutable('-1 minute'));
        foreach ($urls as $url) {
            self::assertSame([$entry['@id']], $found($url), $url);
        }
        self::assertSame('Hampers', self::requestJsonLd(static::createClient(), 'GET', $text['@id'])->toArray()['reference']);
    }

    public function test_a_relation_to_a_resource_that_is_not_a_component_is_a_field(): void
    {
        $client = self::createMcpClient();
        $template = self::createTemplateOf(PageDataWithRoute::class);
        $route = self::newRoute('/brie');
        self::persistAndFlush($route->setRedirect($target = self::newRoute('/cheeses')), $target);
        $routeIri = self::iriOf($route);
        self::loginToMcp($client);

        $entry = self::callToolSuccessfully($client, 'create_page_data', ['type' => 'PageDataWithRoute', 'template' => $template, 'title' => 'Brie', 'path' => '/offers/brie', 'fields' => ['relatedRoute' => $routeIri]]);

        self::assertSame($routeIri, $entry['relatedRoute']);
        self::assertToolRefuses('relatedRoute: send the @id of an existing resource, or null.', $client, 'create_page_data', ['type' => 'PageDataWithRoute', 'title' => 'Brie', 'path' => '/offers/brie-2', 'fields' => ['relatedRoute' => ['path' => '/new']]]);
    }

    public function test_an_entry_can_have_a_parent_whose_path_its_own_must_start_with(): void
    {
        $client = self::createMcpClient();
        self::createTemplateOf(PageDataWithRoute::class);
        $parent = self::createRoutedPageWithComponent('/offers');
        $parentIri = self::iriOf($parent['page']);
        self::loginToMcp($client);
        $arguments = ['type' => 'PageDataWithRoute', 'title' => 'Brie', 'parent' => $parentIri];

        self::assertToolRefuses('route.path: ', $client, 'create_page_data', [...$arguments, 'path' => '/brie']);
        self::assertSame(0, self::countEntities(PageDataWithRoute::class));
        $entry = self::callToolSuccessfully($client, 'create_page_data', [...$arguments, 'path' => '/offers/brie']);
        $child = self::callToolSuccessfully($client, 'create_page_data', ['type' => 'PageDataWithRoute', 'title' => 'Rind', 'parent' => $entry['@id'], 'path' => '/offers/brie/rind']);

        self::assertSame($parentIri, $entry['parentPage']);
        self::assertSame($entry['@id'], $child['parentPageData']['@id'] ?? $child['parentPageData']);
    }

    public static function refusedEntries(): iterable
    {
        yield 'a path in use' => [['path' => '/announcements/taken'], 'route.path: '];
        yield 'a path outside the prefix of the type' => [['path' => '/cheese'], 'route.path: '];
        yield 'an unknown type' => [['type' => 'Page'], '"Page" is not a page data type. The types are AnnouncementPageData, '];
        yield 'an unknown field' => [['fields' => ['nothing' => 1]], 'These fields cannot be set: nothing. The fields are strapline.'];
        yield 'a read-only field' => [['fields' => ['internalCode' => 'X']], 'These fields cannot be set: internalCode.'];
        yield 'the route' => [['fields' => ['route' => null, 'isReachableWithoutRoute' => true, 'liveAt' => 'now', 'page' => '/x', 'title' => 'x']], 'These fields cannot be set: route, isReachableWithoutRoute, liveAt, page, title.'];
        yield 'a component property' => [['fields' => ['text' => '/x']], 'These fields cannot be set: text. The fields are strapline. A component property is filled with add_component, pageData and property.'];
        yield 'components' => [['components' => ['text' => []]], 'These arguments are not accepted: components'];
        yield 'liveAt' => [['liveAt' => 'now'], 'These arguments are not accepted: liveAt'];
        yield 'a page that is not a template' => [['template' => 'ORDINARY'], 'is not a template'];
        yield 'a template that does not exist' => [['template' => '/x'], 'is not the @id of an existing Page'];
        yield 'a script address' => [['fields' => ['strapline' => 'javascript:alert(1)']], 'fields.strapline: text cannot start with "javascript:"'];
    }

    #[DataProvider('refusedEntries')]
    public function test_a_refused_entry_leaves_nothing_behind(array $arguments, string $message): void
    {
        $client = self::createMcpClient();
        self::createTemplateOf(AnnouncementPageData::class);
        $ordinary = self::iriOf(self::createPage('ordinary'));
        self::persistAndFlush(self::newRoute('/announcements/taken')->setRedirect($target = self::newRoute('/target')), $target);
        self::loginToMcp($client);
        if ('ORDINARY' === ($arguments['template'] ?? null)) {
            $arguments['template'] = $ordinary;
        }

        self::assertToolRefuses($message, $client, 'create_page_data', $arguments + ['type' => 'AnnouncementPageData', 'title' => 'Cheese', 'path' => self::PATH]);

        self::assertSame([0, 2], [self::countEntities(AbstractPageData::class), self::countEntities(Route::class)]);
    }

    public function test_the_template_is_asked_for_unless_the_type_has_exactly_one(): void
    {
        $client = self::createMcpClient();
        self::loginToMcp($client);
        $arguments = ['type' => 'AnnouncementPageData', 'title' => 'Cheese', 'path' => self::PATH];

        self::assertToolRefuses('template: no template is known for AnnouncementPageData. Send the @id of one; list_pages with isTemplate lists them.', $client, 'create_page_data', $arguments);
        $templates = [self::createTemplateOf(AnnouncementPageData::class, 'article'), self::createTemplateOf(AnnouncementPageData::class, 'video')];
        self::assertToolRefuses(\sprintf('template: AnnouncementPageData has several templates, so send the @id of one: %s (article), %s (video).', ...$templates), $client, 'create_page_data', $arguments);

        self::assertSame($templates[1], self::callToolSuccessfully($client, 'create_page_data', [...$arguments, 'template' => $templates[1]])['page']);
    }

    public function test_markup_in_the_fields_of_an_entry_is_cleaned_and_the_assistant_is_told(): void
    {
        $client = self::createMcpClient();
        self::createTemplateOf(AnnouncementPageData::class);
        self::loginToMcp($client);

        $result = self::callTool($client, 'create_page_data', ['type' => 'AnnouncementPageData', 'title' => 'Cheese<script>1</script>', 'path' => self::PATH, 'fields' => ['strapline' => '<b onclick="x()">Brie</b>']])['result'];

        $entry = json_decode($result['content'][0]['text'], true);
        self::assertSame(['Cheese', '<b>Brie</b>'], [$entry['title'], $entry['strapline']]);
        self::assertSame('Markup that is not allowed was removed or rewritten in: title, fields.strapline. Check the saved values.', $result['content'][2]['text']);
    }

    public static function refusedComponents(): iterable
    {
        $text = ['property' => 'text', 'type' => 'DummyPublishableComponent'];
        yield 'both places' => [[...$text, 'group' => '/x'], 'Send either group, or pageData and property.'];
        yield 'no property' => [['type' => 'DummyPublishableComponent', 'property' => null], 'Send either group, or pageData and property.'];
        yield 'no place' => [['type' => 'DummyPublishableComponent', 'property' => null, 'pageData' => null], 'Send either group, or pageData and property.'];
        yield 'a property that is not a component property' => [['property' => 'strapline'] + $text, '"strapline" is not a component property of AnnouncementPageData. Its component properties are: picture (DummyUploadableAndPublishable), text (DummyPublishableComponent).'];
        yield 'a property of every page data' => [['property' => 'page'] + $text, '"page" is not a component property'];
        yield 'a type the property does not accept' => [['type' => 'DummyUploadableAndPublishable'] + $text, 'text does not accept DummyUploadableAndPublishable. It accepts DummyPublishableComponent.'];
        yield 'an unknown type' => [['type' => 'Nothing'] + $text, '"Nothing" is not a component type.'];
        yield 'an unknown field' => [$text + ['fields' => ['nothing' => 1]], 'These fields cannot be set: nothing.'];
        yield 'a publication date' => [$text + ['fields' => ['publishedAt' => 'now']], 'These fields cannot be set: publishedAt.'];
        yield 'a missing file' => [['property' => 'picture', 'type' => 'DummyUploadableAndPublishable', 'copyFiles' => ['file' => ['from' => '/nowhere']]], 'is not the @id of an existing Component'];
        yield 'page data that does not exist' => [$text + ['pageData' => '/nowhere'], 'is not the @id of an existing PageData'];
    }

    #[DataProvider('refusedComponents')]
    public function test_a_component_refused_for_a_property_is_never_created(array $arguments, string $message): void
    {
        $client = self::createMcpClient();
        $entry = self::iriOf(self::createEntry(new AnnouncementPageData()));
        self::loginToMcp($client);

        self::assertToolRefuses($message, $client, 'add_component', array_filter($arguments + ['pageData' => $entry], static fn (mixed $value): bool => null !== $value));

        self::assertSame(0, self::countEntities(AbstractComponent::class));
    }

    public function test_a_component_with_no_draft_is_refused_because_it_would_be_public_before_it_is_linked(): void
    {
        $client = self::createMcpClient();
        $entry = self::iriOf(self::createEntry(new PageDataWithParentTypedComponent()));
        self::loginToMcp($client);

        self::assertToolRefuses('DummyHtmlContent has no drafts, so visitors could read it before it is linked. An admin has to add it in the CMS.', $client, 'add_component', ['pageData' => $entry, 'property' => 'component', 'type' => 'DummyHtmlContent', 'fields' => ['html' => 'x']]);

        self::assertSame(0, self::countEntities(AbstractComponent::class));
    }

    public function test_a_property_that_holds_a_component_is_never_replaced(): void
    {
        $client = self::createMcpClient();
        self::persistAndFlush($component = new DummyPublishableComponent());
        $held = self::iriOf($component);
        $announcement = new AnnouncementPageData();
        $announcement->text = self::findByIri($held);
        $entry = self::iriOf(self::createEntry($announcement));
        self::loginToMcp($client);

        self::assertToolRefuses(\sprintf('text already holds %s. Change it with update_component.', $held), $client, 'add_component', ['pageData' => $entry, 'property' => 'text', 'type' => 'DummyPublishableComponent']);

        self::assertSame(1, self::countEntities(DummyPublishableComponent::class));
    }

    public static function publicDates(): iterable
    {
        yield 'live' => ['-1 day'];
        yield 'scheduled' => ['+1 day'];
    }

    #[DataProvider('publicDates')]
    public function test_page_data_visitors_see_takes_no_component(string $liveAt): void
    {
        $client = self::createMcpClient();
        $announcement = self::createEntry(new AnnouncementPageData(), self::PATH, new \DateTimeImmutable($liveAt));
        self::loginToMcp($client);

        self::assertToolRefuses('Visitors can see this page data, now or on a scheduled date.', $client, 'add_component', ['pageData' => self::iriOf($announcement), 'property' => 'text', 'type' => 'DummyPublishableComponent']);

        self::assertSame(0, self::countEntities(AbstractComponent::class));
    }

    public function test_a_link_to_another_property_made_meanwhile_is_kept_and_so_is_this_one(): void
    {
        $client = self::createMcpClient();
        $entry = self::iriOf($announcement = self::createEntry(new AnnouncementPageData()));
        $picture = self::createUploadable(new DummyUploadableAndPublishable());
        self::loginToMcp($client);
        self::linkBeforeTheLinkOfTheNextCall($announcement, 'picture', $picture, 1);

        $text = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry, 'property' => 'text', 'type' => 'DummyPublishableComponent']);

        $saved = self::findByIri($entry);
        self::assertSame([$text['@id'], self::iriOf($picture)], [self::iriOf($saved->text), self::iriOf($saved->picture)]);
    }

    public function test_a_component_whose_property_is_filled_meanwhile_is_reported_and_replaces_nothing(): void
    {
        $client = self::createMcpClient();
        $entry = self::iriOf($announcement = self::createEntry(new AnnouncementPageData()));
        $other = new DummyPublishableComponent();
        self::persistAndFlush($other);
        self::loginToMcp($client);
        self::linkBeforeTheLinkOfTheNextCall($announcement, 'text', $other, 1);

        $message = self::callTool($client, 'add_component', ['pageData' => $entry, 'property' => 'text', 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Late']]);

        self::assertTrue($message['result']['isError']);
        self::assertSame(self::iriOf($other), self::iriOf(self::findByIri($entry)->text));
        $late = self::iriOf(self::getEntityManager()->getRepository(DummyPublishableComponent::class)->findOneBy(['reference' => 'Late']));
        self::assertSame(\sprintf('The component was saved as the draft %s, but text of %s does not hold it: text already holds %s. Change it with update_component. An admin can remove the draft in the CMS.', $late, $entry, self::iriOf($other)), $message['result']['content'][0]['text']);
        self::assertSame($entry, $message['result']['_meta']['cwa.rocks/iri']);
    }

    public function test_a_link_that_loses_every_race_is_reported_with_the_draft_it_left(): void
    {
        $client = self::createMcpClient();
        $entry = self::iriOf($announcement = self::createEntry(new AnnouncementPageData()));
        self::loginToMcp($client);
        self::linkBeforeTheLinkOfTheNextCall($announcement, 'picture', null, 99);

        $message = self::callTool($client, 'add_component', ['pageData' => $entry, 'property' => 'text', 'type' => 'DummyPublishableComponent']);
        BeforeTransactionCallback::once(null);

        $draft = self::iriOf(self::getEntityManager()->getRepository(DummyPublishableComponent::class)->findOneBy([]));
        self::assertTrue($message['result']['isError'], json_encode($message));
        self::assertStringStartsWith(\sprintf('The component was saved as the draft %s, but text of %s does not hold it: ', $draft, $entry), $message['result']['content'][0]['text']);
        self::assertSame(412, $message['result']['_meta']['cwa.rocks/status']);
        self::assertNull(self::findByIri($entry)->text);
    }

    public function test_the_types_are_listed_with_their_templates_fields_and_component_properties(): void
    {
        $client = self::createMcpClient();
        $used = self::createTemplateOf(AnnouncementPageData::class, 'used-by-its-position');
        $older = self::createEntry(new AnnouncementPageData());
        $table = self::getEntityManager()->getClassMetadata(AbstractPageData::class)->getTableName();
        self::getEntityManager()->getConnection()->update($table, ['created_at' => '2020-01-01 00:00:00'], ['id' => (string) $older->getId()]);
        $latest = self::createEntry(new AnnouncementPageData(), template: self::findByIri(self::iriOf($older->page)));
        self::createPage('unrelated', true);
        self::loginToMcp($client);

        $answer = self::callToolSuccessfully($client, 'list_page_data_types');

        $types = array_column($answer['types'], null, 'type');
        self::assertSame(['AnnouncementPageData', 'AnnouncementUpdatePageData', 'PageData'], \array_slice(array_keys($types), 0, 3));
        self::assertEquals([
            'type' => 'AnnouncementPageData',
            'routePrefix' => '/announcements',
            'templates' => [['@id' => self::iriOf($older->page), 'reference' => 'entries', 'title' => 'Entries'], ['@id' => $used, 'reference' => 'used-by-its-position', 'title' => null]],
            'fields' => ['strapline' => 'string'],
            'components' => ['picture' => ['DummyUploadableAndPublishable'], 'text' => ['DummyPublishableComponent']],
            'example' => self::iriOf($latest),
        ], $types['AnnouncementPageData']);
        self::assertSame(['relatedRoute' => '@id of a Route'], $types['PageDataWithRoute']['fields']);
        self::assertSame([[], null, null], [$types['PageData']['templates'], $types['PageData']['routePrefix'], $types['PageData']['example']]);
        self::assertContains('DummyHtmlContent', $types['PageDataWithParentTypedComponent']['components']['component']);
        self::assertSame(['drafts' => true, 'fields' => ['uiClassNames' => 'json', 'uiComponent' => 'string'], 'uploadFields' => ['file']], $answer['componentTypes']['DummyUploadableAndPublishable']);
        self::assertFalse($answer['componentTypes']['DummyHtmlContent']['drafts']);
    }

    public function test_the_types_are_listed_with_the_same_queries_whatever_the_number_of_entries(): void
    {
        $client = self::createMcpClient();
        $first = self::createEntry(new AnnouncementPageData());
        self::loginToMcp($client);
        $session = self::startMcpSession($client);
        $count = static function () use ($client, $session): int {
            QueryCountingMiddleware::reset();
            self::postJsonRpc($client, '/mcp', self::toolCall('list_page_data_types', []), $session)->toArray();

            return QueryCountingMiddleware::count();
        };
        $one = $count();
        foreach (range(1, 5) as $ignored) {
            self::createEntry(new AnnouncementPageData(), template: self::findByIri(self::iriOf($first->page)));
        }

        self::assertSame($one, $count());
    }

    public function test_the_types_are_not_listed_for_an_admin_who_may_not_edit_drafts(): void
    {
        $client = self::createMcpClient(['publishable' => ['permission' => "is_granted('ROLE_SUPER_ADMIN')", 'draft_permission' => "is_granted('ROLE_SUPER_ADMIN')"]]);
        self::loginToMcp($client);

        self::assertToolRefuses('You may not edit drafts on this site.', $client, 'list_page_data_types', []);
    }

    public function test_the_change_history_of_an_entry_names_the_assistant(): void
    {
        $client = self::createSignInClient();
        self::createTemplateOf(AnnouncementPageData::class);
        self::signIn($client);
        $tokens = self::connect($client);
        $client->getKernelBrowser()->setServerParameter('HTTP_AUTHORIZATION', 'Bearer ' . $tokens['access_token']);

        $entry = self::createAnnouncement($client);
        $text = self::callToolSuccessfully($client, 'add_component', ['pageData' => $entry['@id'], 'property' => 'text', 'type' => 'DummyPublishableComponent']);

        $changes = array_map(static fn (ChangeHistoryEntry $change): array => [$change->resourceIri, $change->kind, $change->agentName], self::getEntityManager()->getRepository(ChangeHistoryEntry::class)->findBy(['agentName' => 'Claude'], ['sequence' => 'ASC']));
        self::assertSame([[$entry['@id'], 'create', 'Claude'], [$text['@id'], 'create', 'Claude'], [$entry['@id'], 'update', 'Claude']], $changes);
    }

    private static function createAnnouncement(Client $client): array
    {
        return self::callToolSuccessfully($client, 'create_page_data', ['type' => 'AnnouncementPageData', 'title' => 'Cheese hampers', 'path' => self::PATH]);
    }

    private static function createTemplateOf(string $class, string $reference = 'template'): string
    {
        $template = self::newPage($reference, true);
        $group = self::newComponentGroup('group-' . $reference);
        $template->addComponentGroup($group);
        $position = new ComponentPosition();
        $position->componentGroup = $group;
        $position->pageDataClass = $class;
        $position->pageDataProperty = 'component';
        $position->sortValue = 0;
        self::persistAndFlush($template, $group, $position);

        return self::iriOf($template);
    }

    /**
     * @template T of AbstractPageData
     *
     * @param T $entry
     *
     * @return T
     */
    private static function createEntry(AbstractPageData $entry, ?string $path = null, ?\DateTimeImmutable $liveAt = null, ?Page $template = null): AbstractPageData
    {
        $entry->page = $template ?? self::newPage('entries', true)->setTitle('Entries');
        $route = null === $path ? null : self::newRoute($path)->setPageData($entry);
        $route?->setLiveAt($liveAt);
        self::persistAndFlush(...array_filter([$entry->page, $entry, $route]));

        return $entry;
    }

    private static function linkBeforeTheLinkOfTheNextCall(AnnouncementPageData $entry, string $property, ?AbstractComponent $component, int $times): void
    {
        $manager = self::getEntityManager();
        $metadata = $manager->getClassMetadata(AnnouncementPageData::class);
        $column = $metadata->getSingleAssociationJoinColumnName($property);
        $root = $manager->getClassMetadata($metadata->rootEntityName);
        $version = $root->getColumnName('resourceVersion');
        $id = (string) $entry->getId();
        $value = null === $component ? null : (string) $component->getId();
        $link = static function () use (&$link, &$times, $metadata, $root, $column, $version, $id, $value): void {
            $connection = self::getEntityManager()->getConnection();
            $connection->update($metadata->getTableName(), [$column => $value], ['id' => $id]);
            $connection->executeStatement(\sprintf('UPDATE %s SET %2$s = %2$s + 1 WHERE id = ?', $root->getTableName(), $version), [$id]);
            if (0 < --$times) {
                BeforeTransactionCallback::once($link);
            }
        };
        BeforeTransactionCallback::once(static fn () => BeforeTransactionCallback::once($link));
    }
}
