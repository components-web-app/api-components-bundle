<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\CollaborationState;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\CollaborationState;
use Cwa\ApiBundle\Exception\UnresolvableRelationException;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\BeforeTransactionCallback;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CacheTagsTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class CollaborationStateTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheTagsTrait;
    use JsonTrait;
    use MercureTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SiteTrait;

    private const string COLLECTION = '/_/collaboration_states';

    public function test_an_admin_creates_a_state_for_a_component_with_the_agreed_shape(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $componentIri = self::iriOf(self::createComponent());

        $response = self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $componentIri, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonMatchesSchemaFile('collaboration_state.schema.json');
        self::assertJsonNodeSame('component', $componentIri);
        self::assertJsonNodeNotExists('pageData');
        self::assertJsonNodeSame('field', 'html');
        self::assertJsonNodeSame('state', 'AQID');
        self::assertJsonNodeSame('htmlHash', 'abc');
        self::assertJsonNodeSame('forVersion', 1);
        self::assertJsonNodeSame('_metadata.version', 1);
        self::assertSame('"1"', $response->getHeaders(false)['etag'][0] ?? null);
        self::assertNeverStored($response);
    }

    public function test_an_admin_creates_a_state_for_page_data(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageDataIri = self::iriOf(self::createPageDataWithRoute(null)['pageData']);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['pageData' => $pageDataIri, 'field' => 'title', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonMatchesSchemaFile('collaboration_state.schema.json');
        self::assertJsonNodeSame('pageData', $pageDataIri);
        self::assertJsonNodeNotExists('component');
    }

    public function test_a_state_for_both_a_component_and_page_data_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $componentIri = self::iriOf(self::createComponent());
        $pageDataIri = self::iriOf(self::createPageDataWithRoute(null)['pageData']);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $componentIri, 'pageData' => $pageDataIri, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_state_for_neither_a_component_nor_page_data_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_component_iri_that_does_not_exist_is_a_violation_at_component(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        $iri = self::iriOf($component);
        $manager = static::getEntityManager();
        $manager->getConnection()->delete($manager->getClassMetadata(AbstractComponent::class)->getTableName(), ['id' => (string) $component->getId()]);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $iri, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertUnresolvableRelation('component', $iri);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    #[DataProvider('unresolvableRelationProvider')]
    public function test_a_relation_value_that_matches_no_route_is_a_violation_at_its_field(string $property, string $value): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', self::COLLECTION, [$property => $value, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertUnresolvableRelation($property, $value);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    private static function assertUnresolvableRelation(string $property, string $iri): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeCount('violations', 1);
        self::assertJsonNodeSame('violations[0].propertyPath', $property);
        self::assertJsonNodeSame('violations[0].code', UnresolvableRelationException::CODE);
        self::assertJsonNodeSame('violations[0].message', \sprintf('The item "%s" does not exist.', $iri));
    }

    public static function unresolvableRelationProvider(): iterable
    {
        yield 'a component placeholder' => ['component', '__new__'];
        yield 'a page data placeholder' => ['pageData', '__new__'];
        yield 'a component path no route matches' => ['component', '/no/such/route'];
    }

    public function test_a_second_state_for_the_same_component_and_field_is_422_on_component(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'html');

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($component), 'field' => 'html', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'component');
        self::assertSame(1, self::countEntities(CollaborationState::class));
    }

    public function test_a_second_state_for_the_same_page_data_and_field_is_422_on_page_data(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageData = self::createPageDataWithRoute(null)['pageData'];
        self::createState($pageData, 'title');

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['pageData' => self::iriOf($pageData), 'field' => 'title', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'pageData');
    }

    public function test_a_create_that_loses_a_race_for_the_same_component_and_field_is_422_on_component(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        $id = (string) $component->getId();
        BeforeTransactionCallback::once(static fn () => self::insertCompetingState('component_id', $id, 'html'));

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($component), 'field' => 'html', 'state' => 'MINE', 'htmlHash' => 'mine', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'component');
        self::assertJsonNodeSame('violations[0].message', 'This component already has a state for this field.');
        self::assertSame(['THEIRS'], array_map(static fn (CollaborationState $state): ?string => $state->getState(), self::storedStates()));
    }

    public function test_a_create_that_loses_a_race_for_the_same_page_data_and_field_is_422_on_page_data(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageData = self::createPageDataWithRoute(null)['pageData'];
        $id = (string) $pageData->getId();
        BeforeTransactionCallback::once(static fn () => self::insertCompetingState('page_data_id', $id, 'title'));

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['pageData' => self::iriOf($pageData), 'field' => 'title', 'state' => 'MINE', 'htmlHash' => 'mine', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'pageData');
        self::assertJsonNodeSame('violations[0].message', 'This page data already has a state for this field.');
    }

    public function test_the_same_component_holds_one_state_per_field(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'html');

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($component), 'field' => 'title', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, self::countEntities(CollaborationState::class));
    }

    public function test_a_state_larger_than_8_mb_of_base64_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $componentIri = self::iriOf(self::createComponent());

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $componentIri, 'field' => 'html', 'state' => str_repeat('A', CollaborationState::STATE_MAX_LENGTH + 1), 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'state');
    }

    public function test_a_state_of_8_mb_of_base64_is_stored_whole(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $componentIri = self::iriOf(self::createComponent());
        $state = str_repeat('A', CollaborationState::STATE_MAX_LENGTH);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $componentIri, 'field' => 'html', 'state' => $state, 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        $stored = static::getEntityManager()->getRepository(CollaborationState::class)->findAll();
        self::assertCount(1, $stored);
        self::assertSame($state, $stored[0]->getState());
    }

    public function test_the_collection_filtered_by_component_and_field_returns_that_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        $other = self::createComponent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::createState($component, 'title');
        self::createState($other, 'html');

        $response = $client->request('GET', self::COLLECTION . '?' . http_build_query(['component' => self::iriOf($component), 'field' => 'html']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('member', 1);
        self::assertJsonNodeSame('member[0].@id', $stateIri);
        self::assertEachJsonItemMatchesSchemaFile('collaboration_state.schema.json', json_encode(self::lastJson()['member'], \JSON_THROW_ON_ERROR));
        self::assertNeverStored($response);
    }

    public function test_the_collection_filtered_by_page_data_and_field_returns_that_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageData = self::createPageDataWithRoute(null)['pageData'];
        $stateIri = self::iriOf(self::createState($pageData, 'title'));
        self::createState(self::createComponent(), 'title');

        $client->request('GET', self::COLLECTION . '?' . http_build_query(['pageData' => self::iriOf($pageData), 'field' => 'title']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeCount('member', 1);
        self::assertJsonNodeSame('member[0].@id', $stateIri);
        self::assertJsonNodeSame('member[0].pageData', self::iriOf($pageData));
    }

    public function test_the_collection_is_empty_when_there_is_no_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'title');

        $client->request('GET', self::COLLECTION . '?' . http_build_query(['component' => self::iriOf($component), 'field' => 'html']));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('member', []);
    }

    public function test_a_patch_whose_if_match_is_the_current_version_replaces_the_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $stateIri = self::iriOf(self::createState(self::createComponent(), 'html'));

        $response = self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'BBBB', 'htmlHash' => 'def', 'forVersion' => 1], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('state', 'BBBB');
        self::assertJsonNodeSame('htmlHash', 'def');
        self::assertJsonNodeSame('_metadata.version', 2);
        self::assertSame('"2"', $response->getHeaders(false)['etag'][0] ?? null);
    }

    public function test_a_patch_with_a_stale_if_match_is_412_with_the_current_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $stateIri = self::iriOf(self::createState(self::createComponent(), 'html'));
        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'THEIRS', 'forVersion' => 1], ['If-Match' => '"1"']);

        $response = self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'MINE', 'forVersion' => 1], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('"2"', $response->getHeaders(false)['etag'][0] ?? null);
        self::assertJsonNodeSame('@id', $stateIri);
        self::assertJsonNodeSame('state', 'THEIRS');
        self::assertJsonNodeSame('_metadata.version', 2);
        self::assertNeverStored($response);
    }

    public function test_a_delete_removes_the_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $stateIri = self::iriOf(self::createState(self::createComponent(), 'html'));

        $client->request('DELETE', $stateIri);

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function provideOperations(): iterable
    {
        yield 'the collection' => ['GET', 'collection', false];
        yield 'an item' => ['GET', 'item', false];
        yield 'a create' => ['POST', 'collection', true];
        yield 'a patch' => ['PATCH', 'item', true];
        yield 'a delete' => ['DELETE', 'item', false];
    }

    #[DataProvider('provideOperations')]
    public function test_a_signed_in_user_who_is_not_an_admin_is_forbidden(string $method, string $target, bool $withBody): void
    {
        $client = static::createClient();
        $component = self::createComponent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::loginAsUser($client);

        self::requestJsonLd($client, $method, 'item' === $target ? $stateIri : self::COLLECTION, $withBody ? ['component' => self::iriOf($component), 'field' => 'title', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1] : null);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, self::countEntities(CollaborationState::class));
    }

    #[DataProvider('provideOperations')]
    public function test_an_anonymous_caller_is_refused(string $method, string $target, bool $withBody): void
    {
        $client = static::createClient();
        $component = self::createComponent();
        $stateIri = self::iriOf(self::createState($component, 'html'));

        self::requestJsonLd($client, $method, 'item' === $target ? $stateIri : self::COLLECTION, $withBody ? ['component' => self::iriOf($component), 'field' => 'title', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1] : null);

        self::assertResponseStatusCodeSame(401);
        self::assertSame(1, self::countEntities(CollaborationState::class));
    }

    public function test_a_state_without_for_version_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $componentIri = self::iriOf(self::createComponent());

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => $componentIri, 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'forVersion');
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_state_created_for_an_older_version_is_refused_and_nothing_is_stored(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed</p>']);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($component), 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'forVersion');
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_for_version_follows_the_page_data_version_for_a_page_data_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageDataIri = self::iriOf(self::createPageDataWithRoute(null)['pageData']);
        self::requestJsonLd($client, 'PATCH', $pageDataIri, ['title' => 'Changed']);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['pageData' => $pageDataIri, 'field' => 'title', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 2]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('forVersion', 2);
    }

    public function test_a_state_patch_for_the_current_version_is_stored(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $stateIri = self::iriOf(self::createState(self::createComponent(), 'html'));

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'BBBB', 'forVersion' => 1], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('state', 'BBBB');
        self::assertJsonNodeSame('forVersion', 1);
    }

    public function test_a_state_patch_for_an_older_version_than_its_stored_one_or_the_current_one_is_refused_and_changes_nothing(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed</p>']);
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed again</p>']);

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'BBBB', 'forVersion' => 2], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'forVersion');
        self::assertSame('AQID', self::storedStates()[0]->getState());
    }

    public function test_a_state_patch_without_for_version_keeps_the_stored_value_after_an_outside_write(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed</p>']);

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'FENCED'], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('state', 'FENCED');
        self::assertJsonNodeSame('forVersion', 1);
        self::assertSame(1, self::storedStates()[0]->getForVersion());
    }

    public function test_a_state_patch_resending_its_stored_for_version_keeps_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed</p>']);

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'FENCED', 'forVersion' => 1], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, self::storedStates()[0]->getForVersion());
    }

    public function test_a_state_patch_without_for_version_of_a_row_that_has_none_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $state = self::createState(self::createComponent(), 'html');
        static::getEntityManager()->getConnection()->executeStatement(\sprintf('UPDATE %s SET for_version = NULL', static::getEntityManager()->getClassMetadata(CollaborationState::class)->getTableName()));

        self::requestJsonLd($client, 'PATCH', self::iriOf($state), ['state' => 'BBBB'], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'forVersion');
        self::assertSame('AQID', self::storedStates()[0]->getState());
    }

    public function test_after_an_outside_write_a_state_patch_for_the_new_version_is_stored(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Changed</p>']);

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'BBBB', 'htmlHash' => 'changed', 'forVersion' => 2], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('forVersion', 2);
        self::assertSame(2, self::storedStates()[0]->getForVersion());
    }

    public function test_a_state_patch_never_changes_the_component_or_its_history(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent();
        $stateIri = self::iriOf(self::createState($component, 'html'));
        [$connection, $table] = static::getContainer()->get('cwa_api.repository.change_history_entry')->table();
        $historyBefore = (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table);

        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'BBBB', 'html' => '<p>Sneaked</p>', 'forVersion' => 1], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        $manager = static::getEntityManager();
        $manager->clear();
        $stored = $manager->find(DummyHtmlContent::class, $component->getId());
        self::assertSame('<p>Before</p>', $stored->html);
        self::assertSame(1, $stored->getResourceVersion());
        self::assertSame($historyBefore, (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table));
    }

    public function test_a_state_posted_for_a_draft_is_stored_on_the_draft(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [, $draft] = self::createPublishedWithDraft();

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($draft), 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('component', self::iriOf($draft));
        self::assertSame(self::iriOf($draft), self::iriOf(self::storedStates()[0]->getComponent()));
    }

    public function test_a_state_posted_for_a_published_component_with_a_draft_is_stored_on_the_published_component(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published] = self::publishedWithDraftAtVersionFive($client);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($published), 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertJsonNodeSame('component', self::iriOf($published));
        self::assertSame(self::iriOf($published), self::iriOf(self::storedStates()[0]->getComponent()));
    }

    public function test_a_state_posted_for_a_published_component_with_a_draft_is_checked_against_the_published_version(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published] = self::publishedWithDraftAtVersionFive($client);

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($published), 'field' => 'html', 'state' => 'AQID', 'htmlHash' => 'abc', 'forVersion' => 5]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'forVersion');
        self::assertSame([], self::storedStates());
    }

    public function test_a_draft_and_its_published_component_each_hold_their_own_state_per_field(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published, $draft] = self::createPublishedWithDraft();
        self::createState($published, 'html');

        self::requestJsonLd($client, 'POST', self::COLLECTION, ['component' => self::iriOf($draft), 'field' => 'html', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, self::countEntities(CollaborationState::class));
    }

    public function test_each_state_is_found_by_its_own_resources_iri(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published, $draft] = self::createPublishedWithDraft();
        $publishedStateIri = self::iriOf(self::createState($published, 'html'));
        $draftStateIri = self::iriOf(self::createState($draft, 'html'));

        $client->request('GET', self::COLLECTION . '?' . http_build_query(['component' => self::iriOf($published), 'field' => 'html']));
        self::assertJsonNodeCount('member', 1);
        self::assertJsonNodeSame('member[0].@id', $publishedStateIri);

        $client->request('GET', self::COLLECTION . '?' . http_build_query(['component' => self::iriOf($draft), 'field' => 'html']));
        self::assertJsonNodeCount('member', 1);
        self::assertJsonNodeSame('member[0].@id', $draftStateIri);
    }

    public function test_publishing_a_draft_deletes_its_state_and_keeps_the_published_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published, $draft] = self::createPublishedWithDraft();
        $publishedStateIri = self::iriOf(self::createState($published, 'html'));
        self::createState($draft, 'html');

        self::requestJsonLd($client, 'PATCH', self::iriOf($draft), ['publishedAt' => 'now']);

        self::assertResponseStatusCodeSame(200);
        self::assertResourceNotExists(self::iriOf($draft));
        $states = self::storedStates();
        self::assertCount(1, $states);
        self::assertSame($publishedStateIri, self::iriOf($states[0]));
    }

    public function test_a_never_published_draft_keeps_its_state_and_version_when_first_published(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $draft = self::createPublishable();
        self::createState($draft, 'html');

        self::requestJsonLd($client, 'PATCH', self::iriOf($draft), ['publishedAt' => 'now']);

        self::assertResponseStatusCodeSame(200);
        $state = self::storedStates()[0];
        self::assertSame(self::iriOf($draft), self::iriOf($state->getComponent()));
        self::assertSame(1, $state->getForVersion());
    }

    public function test_a_new_draft_after_a_publish_starts_with_no_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published, $draft] = self::createPublishedWithDraft();
        self::createState($draft, 'html');
        self::requestJsonLd($client, 'PATCH', self::iriOf($draft), ['publishedAt' => 'now']);

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'new draft']);

        self::assertResponseStatusCodeSame(200);
        $newDraftIri = $response->toArray()['@id'];
        $client->request('GET', self::COLLECTION . '?' . http_build_query(['component' => $newDraftIri, 'field' => 'html']));
        self::assertJsonNodeSame('member', []);
    }

    public function test_deleting_a_component_deletes_its_states(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'html');
        self::createState($component, 'title');
        self::createState(self::createComponent(), 'html');

        $client->request('DELETE', self::iriOf($component));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, self::countEntities(CollaborationState::class));
    }

    public function test_deleting_page_data_deletes_its_states(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageData = self::createPageDataWithRoute(null)['pageData'];
        self::createState($pageData, 'title');

        $client->request('DELETE', self::iriOf($pageData));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_deleting_an_orphaned_component_deletes_its_states(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'html');

        self::requestJsonLd($client, 'POST', '/_/content_health/delete', ['iris' => [self::iriOf($component)]]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('deleted.components', [self::iriOf($component)]);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_state_is_not_an_orphan_and_does_not_make_its_component_used(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createComponent();
        self::createState($component, 'html');

        self::requestJsonLd($client, 'POST', '/_/content_health/scan');
        $client->request('GET', '/_/content_health');

        self::assertJsonNodeSame('components', [self::iriOf($component)]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideWrites(): iterable
    {
        yield 'a create' => ['POST'];
        yield 'a patch' => ['PATCH'];
        yield 'a delete' => ['DELETE'];
    }

    #[DataProvider('provideWrites')]
    public function test_a_state_write_publishes_nothing_and_purges_nothing_of_its_component(string $method): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createPublishable(new \DateTimeImmutable('-1 hour'));
        $componentIri = self::iriOf($component);
        $existing = 'POST' === $method ? null : self::iriOf(self::createState($component, 'html'));
        HubStub::clearPublished();

        self::requestJsonLd($client, $method, $existing ?? self::COLLECTION, 'DELETE' === $method ? null : ['component' => $componentIri, 'field' => 'html', 'state' => 'BBBB', 'htmlHash' => 'abc', 'forVersion' => 1]);

        self::assertResponseIsSuccessful();
        self::assertNoMercureUpdatePublished();
        self::assertCacheTagNotPurged($componentIri);
    }

    private static function createHtmlContent(): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = '<p>Before</p>';
        static::persistAndFlush($component);

        return $component;
    }

    private static function insertCompetingState(string $joinColumn, string $resourceId, string $field): void
    {
        $manager = static::getEntityManager();
        $manager->getConnection()->insert($manager->getClassMetadata(CollaborationState::class)->getTableName(), ['id' => (string) Uuid::uuid4(), $joinColumn => $resourceId, 'field' => $field, 'state' => 'THEIRS', 'html_hash' => 'theirs', 'for_version' => 1, 'resource_version' => 1]);
    }

    private static function createComponent(): DummyComponent
    {
        $component = new DummyComponent();
        static::persistAndFlush($component);

        return $component;
    }

    private static function createState(AbstractComponent|AbstractPageData $resource, string $field): CollaborationState
    {
        $manager = static::getEntityManager();
        $state = new CollaborationState();
        if ($resource instanceof AbstractComponent) {
            $state->setComponent($manager->find($resource::class, $resource->getId()));
        } else {
            $state->setPageData($manager->find($resource::class, $resource->getId()));
        }
        $state->setField($field);
        $state->setState('AQID');
        $state->setHtmlHash('hash');
        $state->setForVersion($resource->getResourceVersion());
        static::persistAndFlush($state);

        return $state;
    }

    /**
     * @return list<CollaborationState>
     */
    private static function storedStates(): array
    {
        $manager = static::getEntityManager();
        $manager->clear();

        return $manager->getRepository(CollaborationState::class)->findAll();
    }

    /**
     * @return array{0: AbstractComponent, 1: AbstractComponent}
     */
    private static function publishedWithDraftAtVersionFive($client): array
    {
        [$published, $draft] = self::createPublishedWithDraft();
        for ($edit = 1; $edit <= 4; ++$edit) {
            self::requestJsonLd($client, 'PATCH', self::iriOf($draft), ['reference' => 'edit ' . $edit]);
            self::assertResponseIsSuccessful();
        }
        self::assertSame(5, self::findByIri(self::iriOf($draft))->getResourceVersion());

        return [$published, $draft];
    }

    private static function assertNeverStored(ResponseInterface $response): void
    {
        $cacheControl = $response->getHeaders(false)['cache-control'][0] ?? '';
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
    }
}
