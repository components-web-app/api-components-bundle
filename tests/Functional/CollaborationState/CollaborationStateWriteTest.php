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
use Cwa\ApiBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Doctrine\BeforeTransactionCallback;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\PublishableTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;

final class CollaborationStateWriteTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use JsonTrait;
    use MercureTrait;
    use PublishableTrait;
    use ResourceTrait;
    use SiteTrait;

    private const string CLIENT_ID = '0f9a4d1c-9c3e-4a4f-8f43-6c1f2f0b8d21';

    public function test_a_component_patch_with_a_new_state_creates_it_for_the_version_the_write_leaves(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'collaborationStates' => ['html' => ['state' => 'AQID', 'htmlHash' => 'after']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('_metadata.version', 2);
        $state = self::onlyStoredState();
        self::assertSame(self::iriOf($component), self::iriOf($state->getComponent()));
        self::assertSame('html', $state->getField());
        self::assertSame('AQID', $state->getState());
        self::assertSame('after', $state->getHtmlHash());
        self::assertSame(2, $state->getForVersion());
        self::assertSame('<p>After</p>', self::storedHtml($component));
    }

    public function test_a_component_patch_with_a_state_and_its_current_version_replaces_it(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        self::createState($component, 'html');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'collaborationStates' => ['html' => ['state' => 'BBBB', 'htmlHash' => 'after', 'version' => 1]]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        $state = self::onlyStoredState();
        self::assertSame('BBBB', $state->getState());
        self::assertSame('after', $state->getHtmlHash());
        self::assertSame(2, $state->getForVersion());
        self::assertSame(2, $state->getResourceVersion());
    }

    public function test_a_stale_state_version_refuses_the_whole_write_and_changes_neither(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        $stateIri = self::iriOf(self::createState($component, 'html'));
        self::requestJsonLd($client, 'PATCH', $stateIri, ['state' => 'THEIRS', 'forVersion' => 1], ['If-Match' => '"1"']);

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Mine</p>', 'collaborationStates' => ['html' => ['state' => 'MINE', 'htmlHash' => 'mine', 'version' => 1]]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('"1"', $response->getHeaders(false)['etag'][0] ?? null);
        self::assertJsonNodeSame('@id', self::iriOf($component));
        self::assertJsonNodeSame('html', '<p>Before</p>');
        self::assertSame('<p>Before</p>', self::storedHtml($component));
        self::assertSame('THEIRS', self::onlyStoredState()->getState());
    }

    public function test_a_new_state_where_one_already_exists_refuses_the_whole_write(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        self::createState($component, 'html');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Mine</p>', 'collaborationStates' => ['html' => ['state' => 'MINE', 'htmlHash' => 'mine']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('<p>Before</p>', self::storedHtml($component));
        self::assertSame('AQID', self::onlyStoredState()->getState());
    }

    public function test_a_new_state_that_loses_a_race_refuses_the_whole_write_with_412(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        $id = (string) $component->getId();
        BeforeTransactionCallback::once(static function () use ($id): void {
            $manager = static::getEntityManager();
            $manager->getConnection()->insert($manager->getClassMetadata(CollaborationState::class)->getTableName(), ['id' => (string) \Ramsey\Uuid\Uuid::uuid4(), 'component_id' => $id, 'field' => 'html', 'state' => 'THEIRS', 'html_hash' => 'theirs', 'for_version' => 1, 'resource_version' => 1]);
        });

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Mine</p>', 'collaborationStates' => ['html' => ['state' => 'MINE', 'htmlHash' => 'mine']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertJsonNodeSame('html', '<p>Before</p>');
        self::assertSame('<p>Before</p>', self::storedHtml($component));
        self::assertSame('THEIRS', self::onlyStoredState()->getState());
    }

    public function test_a_state_version_for_a_state_that_no_longer_exists_refuses_the_whole_write(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Mine</p>', 'collaborationStates' => ['html' => ['state' => 'MINE', 'htmlHash' => 'mine', 'version' => 1]]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('<p>Before</p>', self::storedHtml($component));
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_stale_component_if_match_refuses_the_whole_write_and_changes_neither(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        self::createState($component, 'html');
        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Theirs</p>'], ['If-Match' => '"1"']);

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Mine</p>', 'collaborationStates' => ['html' => ['state' => 'MINE', 'htmlHash' => 'mine', 'version' => 1]]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(412);
        self::assertSame('"2"', $response->getHeaders(false)['etag'][0] ?? null);
        self::assertJsonNodeSame('html', '<p>Theirs</p>');
        self::assertSame('<p>Theirs</p>', self::storedHtml($component));
        self::assertSame('AQID', self::onlyStoredState()->getState());
    }

    public function test_a_state_for_a_field_the_body_does_not_write_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['uiComponent' => 'Wide', 'collaborationStates' => ['html' => ['state' => 'AQID', 'htmlHash' => 'before']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'collaborationStates[html]');
        self::assertSame(0, self::countEntities(CollaborationState::class));
        self::assertSame(1, self::storedVersion($component));
    }

    public function test_a_state_for_a_field_the_class_does_not_have_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'missing' => 'x', 'collaborationStates' => ['missing' => ['state' => 'AQID', 'htmlHash' => 'after']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonNodeSame('violations[0].propertyPath', 'collaborationStates[missing]');
        self::assertSame(0, self::countEntities(CollaborationState::class));
        self::assertSame('<p>Before</p>', self::storedHtml($component));
    }

    public function test_a_state_without_its_state_or_hash_is_refused(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'collaborationStates' => ['html' => ['state' => '']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['collaborationStates[html].htmlHash', 'collaborationStates[html].state'], self::violationPaths());
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_a_write_whose_field_is_unchanged_records_the_unchanged_version(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Same</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>Same</p>', 'collaborationStates' => ['html' => ['state' => 'AQID', 'htmlHash' => 'same']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('_metadata.version', 1);
        self::assertSame(1, self::onlyStoredState()->getForVersion());
    }

    public function test_the_write_is_recorded_in_history_without_the_state(): void
    {
        $client = self::createHistoryClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        self::clearHistory();

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'collaborationStates' => ['html' => ['state' => 'AQID', 'htmlHash' => 'after']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        $entries = self::entriesFor($client, self::iriOf($component));
        self::assertCount(1, $entries);
        self::assertSame(['html' => '<p>After</p>'], $entries[0]['after']);
    }

    public function test_the_mercure_updates_and_last_write_carry_no_state(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createPublishable(new \DateTimeImmutable('-1 hour'));
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['reference' => 'changed', 'collaborationStates' => ['reference' => ['state' => 'SECRETSTATE', 'htmlHash' => 'changed']]], ['If-Match' => '"1"', 'X-CWA-Client-Id' => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('collaborationStates');
        self::assertJsonNodeSame('_metadata.lastWrite.clientId', self::CLIENT_ID);
        self::assertNotEmpty(self::mercureUpdates());
        foreach (self::mercureUpdates() as $update) {
            self::assertStringNotContainsString('collaborationStates', $update->getData());
            self::assertStringNotContainsString('SECRETSTATE', $update->getData());
        }
    }

    public function test_a_page_data_patch_with_a_state_saves_both(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $pageData = self::createPageDataWithRoute(null)['pageData'];

        self::requestJsonLd($client, 'PATCH', self::iriOf($pageData), ['title' => 'After', 'collaborationStates' => ['title' => ['state' => 'AQID', 'htmlHash' => 'after']]]);

        self::assertResponseStatusCodeSame(200);
        $state = self::onlyStoredState();
        self::assertSame(self::iriOf($pageData), self::iriOf($state->getPageData()));
        self::assertNull($state->getComponent());
        self::assertSame(2, $state->getForVersion());
    }

    public function test_a_caller_who_may_not_write_the_component_writes_no_state(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_USER']);
        $component = self::createHtmlContent('<p>Before</p>');

        self::requestJsonLd($client, 'PATCH', self::iriOf($component), ['html' => '<p>After</p>', 'collaborationStates' => ['html' => ['state' => 'AQID', 'htmlHash' => 'after']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::countEntities(CollaborationState::class));
    }

    public function test_the_first_edit_of_a_published_component_saves_the_state_on_the_new_draft(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $published = self::createPublishable(new \DateTimeImmutable('-1 hour'));

        self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'draft text', 'collaborationStates' => ['reference' => ['state' => 'AQID', 'htmlHash' => 'draft']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        $draftIri = self::jsonNode('@id');
        self::assertNotSame(self::iriOf($published), $draftIri);
        $state = self::onlyStoredState();
        self::assertSame($draftIri, self::iriOf($state->getComponent()));
        self::assertSame(1, $state->getForVersion());
    }

    public function test_a_write_to_a_published_iri_with_a_draft_saves_the_state_on_the_draft(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        [$published, $draft] = self::createPublishedWithDraft();

        self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'draft text', 'collaborationStates' => ['reference' => ['state' => 'AQID', 'htmlHash' => 'draft']]]);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('@id', self::iriOf($draft));
        $state = self::onlyStoredState();
        self::assertSame(self::iriOf($draft), self::iriOf($state->getComponent()));
        self::assertSame(2, $state->getForVersion());
    }

    public function test_an_editor_who_may_only_edit_drafts_saves_into_the_draft_and_its_own_state(): void
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');
        $published = new DummyPublishableCustomComponent();
        $published->reference = 'published';
        $published->setCustomPublishedAt(new \DateTime('-1 hour'));
        self::persistAndFlush($published);

        self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'edited', 'collaborationStates' => ['reference' => ['state' => 'AQID', 'htmlHash' => 'edited']]], ['If-Match' => '"1"']);

        self::assertResponseStatusCodeSame(200);
        $draftIri = self::jsonNode('@id');
        self::assertNotSame(self::iriOf($published), $draftIri);
        self::assertSame($draftIri, self::iriOf(self::onlyStoredState()->getComponent()));
        self::assertSame('published', self::reloaded($published)->reference);
    }

    public function test_collaboration_states_is_documented_as_write_only(): void
    {
        $client = static::createClient();

        $documentation = $client->request('GET', '/docs.jsonld', ['headers' => ['Accept' => 'application/ld+json']])->toArray();

        $property = self::supportedProperty($documentation, 'DummyHtmlContent', 'collaborationStates');
        self::assertTrue($property['writeable'] ?? $property['hydra:writeable']);
        self::assertFalse($property['readable'] ?? $property['hydra:readable']);
    }

    public function test_collaboration_states_is_never_read_back(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $component = self::createHtmlContent('<p>Before</p>');
        self::createState($component, 'html');

        $client->request('GET', self::iriOf($component));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeNotExists('collaborationStates');
    }

    private static function createHtmlContent(string $html): DummyHtmlContent
    {
        $component = new DummyHtmlContent();
        $component->html = $html;
        self::persistAndFlush($component);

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
        $state->setForVersion(1);
        static::persistAndFlush($state);

        return $state;
    }

    private static function onlyStoredState(): CollaborationState
    {
        $manager = static::getEntityManager();
        $manager->clear();
        $states = $manager->getRepository(CollaborationState::class)->findAll();
        self::assertCount(1, $states);

        return $states[0];
    }

    private static function storedHtml(DummyHtmlContent $component): ?string
    {
        return self::reloaded($component)->html;
    }

    private static function storedVersion(AbstractComponent $component): int
    {
        return self::reloaded($component)->getResourceVersion();
    }

    /**
     * @template T of object
     *
     * @param T $resource
     *
     * @return T
     */
    private static function reloaded(object $resource): object
    {
        $manager = static::getEntityManager();
        $manager->clear();

        return $manager->find($resource::class, $resource->getId());
    }

    /**
     * @return list<string>
     */
    private static function violationPaths(): array
    {
        $paths = array_map(static fn (array $violation): string => $violation['propertyPath'], self::jsonNode('violations'));
        sort($paths);

        return $paths;
    }

    /**
     * @param array<string, mixed> $documentation
     *
     * @return array<string, mixed>
     */
    private static function supportedProperty(array $documentation, string $class, string $property): array
    {
        foreach ($documentation['supportedClass'] ?? $documentation['hydra:supportedClass'] ?? [] as $supportedClass) {
            if (($supportedClass['title'] ?? $supportedClass['hydra:title'] ?? null) !== $class) {
                continue;
            }
            foreach ($supportedClass['supportedProperty'] ?? $supportedClass['hydra:supportedProperty'] ?? [] as $supportedProperty) {
                if (($supportedProperty['title'] ?? $supportedProperty['hydra:title'] ?? null) === $property) {
                    return $supportedProperty;
                }
            }
        }
        self::fail(\sprintf('%s has no supported property %s', $class, $property));
    }
}
