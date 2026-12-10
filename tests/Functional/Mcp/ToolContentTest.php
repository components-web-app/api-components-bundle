<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Form\TestType;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

class ToolContentTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use McpTrait;
    use SiteTrait;

    public function test_script_never_reaches_a_draft_and_the_assistant_is_told(): void
    {
        $client = self::createMcpClient();
        $group = self::createHiddenGroup();
        self::loginToMcp($client);

        $added = self::callTool($client, 'add_component', ['group' => $group, 'type' => 'DummyHtmlContent', 'fields' => ['html' => '<p class="a">Fish &amp; chips<img src=x onerror=alert(1)></p>']]);
        $component = json_decode($added['result']['content'][0]['text'], true);
        self::assertSame('<p class="a">Fish &amp; chips<img src="x" /></p>', $component['html']);
        self::assertSame('Markup that is not allowed was removed or rewritten in: fields.html. Check the saved values.', $added['result']['content'][1]['text']);

        $updated = self::callTool($client, 'update_component', ['iri' => $component['@id'], 'fields' => ['html' => '<a href="/ok" to="javascript:alert(1)">x</a>', 'uiClassNames' => ['<script>1</script>wide']]]);
        self::assertSame('Markup that is not allowed was removed or rewritten in: fields.html, fields.uiClassNames.0. Check the saved values.', $updated['result']['content'][1]['text']);
        self::assertSame('<a href="/ok">x</a>', self::findByIri($component['@id'])->html);
        self::assertSame(['wide'], self::findByIri($component['@id'])->uiClassNames);

        $plain = self::callTool($client, 'update_component', ['iri' => $component['@id'], 'fields' => ['html' => 'Fish & chips']]);
        self::assertCount(1, $plain['result']['content']);
        self::assertSame('Fish & chips', self::findByIri($component['@id'])->html);
    }

    public function test_a_script_link_is_refused_and_nothing_is_saved(): void
    {
        $client = self::createMcpClient();
        $group = self::createHiddenGroup();
        self::loginToMcp($client);
        $components = self::countEntities(DummyHtmlContent::class);

        self::assertToolRefuses('fields.html: text cannot start with "javascript:"', $client, 'add_component', ['group' => $group, 'type' => 'DummyHtmlContent', 'fields' => ['html' => " Java\tScript:alert(1)"]]);

        self::assertSame($components, self::countEntities(DummyHtmlContent::class));
    }

    public function test_the_text_of_pages_and_groups_is_cleaned_too(): void
    {
        $client = self::createMcpClient();
        $layout = self::iriOf(self::createLayout('main'));
        self::loginToMcp($client);

        $page = self::callToolSuccessfully($client, 'create_page', ['reference' => 'cardiff', 'title' => 'Cardiff<script>1</script>', 'metaDescription' => '<img src=x onerror=1>Shop', 'path' => '/cardiff', 'layout' => $layout, 'uiComponent' => 'Primary']);
        $group = self::callToolSuccessfully($client, 'create_component_group', ['owner' => $page['@id'], 'name' => 'primary<script>1</script>']);

        self::assertSame(['Cardiff', '<img src="x" />Shop'], [$page['title'], $page['metaDescription']]);
        self::assertSame('primary_' . $page['@id'], $group['reference']);
    }

    public static function privateListings(): iterable
    {
        foreach (['ROLE_CMS_ADMIN', 'ROLE_SUPER_ADMIN'] as $role) {
            foreach (['/users', '/_/site_config_parameters', '/dummy_resource_with_filters'] as $iri) {
                yield $role . ' ' . $iri => [$role, $iri];
            }
        }
    }

    #[DataProvider('privateListings')]
    public function test_no_assistant_reads_users_or_settings_through_a_collection(string $role, string $resourceIri): void
    {
        $client = self::createMcpClient();
        $group = self::createHiddenGroup();
        self::createSiteConfigParameter('secretKey', 'secretValue');
        self::createUser(['ROLE_USER'], 'victim', 'victim@example.com');
        self::loginToMcp($client, [$role]);

        self::assertToolRefuses(\sprintf('"%s" does not list site content', $resourceIri), $client, 'add_component', ['group' => $group, 'type' => 'Collection', 'fields' => ['resourceIri' => $resourceIri]]);
        self::assertSame(0, self::countEntities(Collection::class));

        $listing = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'Collection', 'fields' => ['resourceIri' => '/_/pages']]);
        self::assertToolRefuses(\sprintf('"%s" does not list site content', $resourceIri), $client, 'update_component', ['iri' => $listing['@id'], 'fields' => ['resourceIri' => $resourceIri]]);

        $existing = self::findByIri($listing['@id']);
        $existing->setResourceIri($resourceIri);
        self::persistAndFlush($existing);
        foreach ([['get_resource', ['iri' => $listing['@id']]], ['update_component', ['iri' => $listing['@id'], 'fields' => ['perPage' => 5]]]] as [$tool, $arguments]) {
            $result = self::callTool($client, $tool, $arguments)['result'];

            self::assertFalse($result['isError'] ?? false);
            self::assertSame(\sprintf('The listing of %s was refused: assistants can only read site content.', $resourceIri), $result['content'][1]['text']);
            self::assertArrayNotHasKey('collection', json_decode($result['content'][0]['text'], true));
            self::assertSame([], json_decode($result['content'][0]['text'], true)['_metadata']['collection']['queryParameters']);
            self::assertDoesNotMatchRegularExpression('/victim|secret/', json_encode($result));
        }
    }

    public function test_a_listing_of_page_data_still_works(): void
    {
        $client = self::createMcpClient();
        $group = self::createHiddenGroup();
        $pageData = self::iriOf(self::createPageDataWithRoute('/news')['pageData']);
        self::loginToMcp($client);

        $added = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'Collection', 'fields' => ['resourceIri' => \dirname($pageData)]]);
        $read = self::callToolSuccessfully($client, 'get_resource', ['iri' => $added['@id']]);

        self::assertSame([$pageData], array_column($added['collection']['member'], '@id'));
        self::assertSame([$pageData], array_column($read['collection']['member'], '@id'));
        self::assertSame(['page', 'perPage'], $read['_metadata']['collection']['queryParameters']);
    }

    public function test_a_form_is_read_without_its_fields_choices_or_values(): void
    {
        $client = self::createMcpClient();
        $form = new Form();
        $form->formType = TestType::class;
        self::persistAndFlush($form);
        $iri = self::iriOf($form);
        self::loginToMcp($client);

        $read = self::callToolSuccessfully($client, 'get_resource', ['iri' => $iri]);

        self::assertSame(TestType::class, $read['formType']);
        self::assertNull($read['formView'] ?? null);
        self::assertNotNull(self::requestJsonLd($client, 'GET', $iri)->toArray()['formView']);
    }

    public function test_the_access_control_of_the_application_applies_to_what_a_tool_writes(): void
    {
        $client = self::createMcpClient();
        $layout = self::iriOf(self::createLayout('main'));
        self::loginToMcp($client);
        $page = ['reference' => 'cardiff', 'title' => 'Cardiff', 'path' => '/cardiff', 'layout' => $layout, 'uiComponent' => 'Primary'];

        self::assertToolRefuses('Access Denied', $client, 'create_page', $page, 'http://locked.example.com/mcp');
        self::assertSame(0, self::countEntities(Page::class));

        self::callToolSuccessfully($client, 'create_page', $page);
        self::assertSame(1, self::countEntities(Page::class));
    }

    private static function createHiddenGroup(): string
    {
        self::createRoutedPageWithComponent('/hidden', new DummyHtmlContent());
        self::setRouteLiveAt('/hidden', null);

        return self::iriOf(self::getEntityManager()->getRepository(ComponentGroup::class)->findOneBy([]));
    }
}
