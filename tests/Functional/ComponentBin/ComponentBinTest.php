<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\ComponentBin;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\Component\ComponentSiteTrait;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ComponentBinTest extends FunctionalTestCase
{
    use ComponentBinTrait;
    use ComponentSiteTrait;

    public function test_binning_a_position_takes_it_out_of_its_group_and_changes_nothing_else(): void
    {
        $names = self::createGroupWithPositions('A0 B1 C2');
        $client = self::adminClient();

        $response = self::bin($client, $names['B']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame($names['B'], $response->toArray()['@id']);
        self::assertSame([], array_intersect(['componentGroup', 'deletedAt', 'deletedFrom', 'binned'], array_keys($response->toArray())));
        self::assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0]);
        self::assertGroupHoldsPositions($names['group'], 'A0 C2', $names);
        $stored = self::storedPosition($names['B']);
        self::assertSame(1, $stored->sortValue);
        self::assertNotNull($stored->component);
        self::assertSame($names['group'], self::iriOf($stored->getDeletedFrom()));
        self::assertEqualsWithDelta(time(), $stored->getDeletedAt()->getTimestamp(), 30);
    }

    public function test_a_position_added_in_a_component_write_with_no_group_is_refused(): void
    {
        $client = self::adminClient();

        $response = self::requestJsonLd($client, 'POST', '/component/dummy_components', ['componentPositions' => [new \stdClass()]]);

        self::assertSame([422, ['componentPositions[0].componentGroup']], [$response->getStatusCode(), array_column($response->toArray(false)['violations'] ?? [], 'propertyPath')], $response->getContent(false));
    }

    public function test_restoring_puts_a_position_back_where_it_was(): void
    {
        $names = self::createGroupWithPositions('A0 B1 C2');
        $client = self::adminClient();
        self::bin($client, $names['B']);

        $response = self::restoreFromBin($client, $names['B']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame($names['group'], $response->toArray()['componentGroup']);
        self::assertGroupHoldsPositions($names['group'], 'A0 B1 C2', $names);
        $stored = self::storedPosition($names['B']);
        self::assertSame([false, null, null], [$stored->isBinned(), $stored->getDeletedAt(), $stored->getDeletedFrom()]);
    }

    public function test_restoring_into_a_reordered_group_keeps_the_place_by_its_sort_value(): void
    {
        $names = self::createGroupWithPositions('A0 B1 C2');
        $client = self::adminClient();
        self::bin($client, $names['B']);
        self::assertSame(200, self::sendOrder($client, $names['group'], [$names['C'], $names['A']])->getStatusCode());

        self::restoreFromBin($client, $names['B']);

        self::assertResponseStatusCodeSame(200);
        $group = self::findByIri($names['group']);
        self::assertInstanceOf(ComponentGroup::class, $group);
        static::getEntityManager()->refresh($group);
        $values = $group->componentPositions->map(static fn (ComponentPosition $position): ?int => $position->sortValue)->toArray();
        self::assertSame([3, 3], [\count($values), \count(array_unique($values))]);
    }

    public function test_an_order_naming_a_binned_position_ignores_it(): void
    {
        $names = self::createGroupWithPositions('A0 B1 C2');
        $client = self::adminClient();
        self::bin($client, $names['B']);

        $response = self::sendOrder($client, $names['group'], [$names['C'], $names['B'], $names['A']]);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([$names['C'], $names['A']], $response->toArray()['componentPositions']);
        self::assertTrue(self::storedPosition($names['B'])->isBinned());
    }

    public function test_binning_frees_a_place_in_a_full_group_and_a_restore_into_a_full_group_is_refused(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        self::setMaxComponents($names['group'], 2);
        $component = self::createDummyComponent();
        $client = self::adminClient();
        self::bin($client, $names['B']);

        $added = self::requestJsonLd($client, 'POST', '/_/component_positions', ['componentGroup' => $names['group'], 'component' => $component]);
        self::assertSame(201, $added->getStatusCode(), $added->getContent(false));

        self::assertRefused(409, 'group_full', self::restoreFromBin($client, $names['B']));
        self::assertTrue(self::storedPosition($names['B'])->isBinned());
    }

    public function test_a_restore_of_a_type_the_group_no_longer_takes_is_refused(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        $client = self::adminClient();
        self::bin($client, $names['B']);
        self::setAllowedComponent($names['group'], '/component/dummy_publishable_components');

        self::assertRefused(409, 'component_not_allowed', self::restoreFromBin($client, $names['B']));
        self::assertTrue(self::storedPosition($names['B'])->isBinned());
    }

    public function test_a_restore_of_a_type_that_must_be_allowed_by_name_is_refused(): void
    {
        $names = self::createGroupWithPositions('A0');
        $position = self::addRestrictedComponentPosition($names['group'], 1);
        $client = self::adminClient();
        self::bin($client, $position);

        self::assertRefused(409, 'component_not_allowed', self::restoreFromBin($client, $position));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideUiRules(): iterable
    {
        yield 'ui' => [['ui' => ['Allowed']]];
        yield 'styles' => [['styles' => ['allowed']]];
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('provideUiRules')]
    public function test_a_restore_of_a_ui_the_group_no_longer_takes_is_refused(array $rule): void
    {
        $names = self::createGroupWithPositions('A0');
        $position = self::addPositionTo($names['group'], self::createComponentWithUi('Other', ['other']), 1);
        $client = self::adminClient();
        self::bin($client, $position);
        self::setAllowedComponentUi($names['group'], ['/component/dummy_components' => $rule]);

        self::assertRefused(409, 'ui_not_allowed', self::restoreFromBin($client, $position));
    }

    public function test_a_restore_into_a_group_now_inside_the_component_is_refused(): void
    {
        [$outer, $inner] = [new DummyComponent(), new DummyComponent()];
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($outer, $inner): void {
            $cwa->component($inner)->group('inner')->add($outer);
            $cwa->component($outer)->group('outer');
            self::addPage($cwa, 'home', $inner);
        });
        [$position] = self::positionsOf($outer);
        $client = self::adminClient();
        self::bin($client, $position);
        $group = static::getEntityManager()->find(DummyComponent::class, $outer->getId())->getComponentGroups()->first();
        $placed = self::requestJsonLd($client, 'POST', '/_/component_positions', ['componentGroup' => self::iriOf($group), 'component' => self::iriOf($inner)]);
        self::assertSame(201, $placed->getStatusCode(), $placed->getContent(false));

        self::assertRefused(409, 'inside_itself', self::restoreFromBin($client, $position));
    }

    public function test_a_restore_when_the_original_group_has_gone_is_refused_and_the_component_can_be_moved_instead(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        $other = self::createGroupWithPositions('X0', 'other');
        $client = self::adminClient();
        self::bin($client, $names['B']);
        self::assertSame(204, $client->request('DELETE', $names['group'])->getStatusCode());

        self::assertRefused(409, 'group_gone', self::restoreFromBin($client, $names['B']));

        $component = self::iriOf(self::storedPosition($names['B'])->component);
        $moved = self::requestJsonLd($client, 'POST', $component . '/move', ['from' => ['componentPosition' => $names['B']], 'to' => ['componentGroup' => $other['group'], 'before' => $other['X']]]);
        self::assertSame(200, $moved->getStatusCode(), $moved->getContent(false));
        self::assertSame($names['B'], $moved->toArray()['componentPosition']);
        $stored = self::storedPosition($names['B']);
        self::assertSame([false, null, $other['group']], [$stored->isBinned(), $stored->getDeletedFrom(), self::iriOf($stored->componentGroup)]);
    }

    public function test_a_restore_when_the_component_has_gone_is_refused(): void
    {
        $names = self::createGroupWithPositions('A0');
        $client = self::adminClient();
        self::bin($client, $names['A']);
        $entityManager = static::getEntityManager();
        $entityManager->getConnection()->executeStatement(\sprintf('UPDATE %s SET component_id = NULL', $entityManager->getClassMetadata(ComponentPosition::class)->getTableName()));
        $entityManager->clear();

        self::assertRefused(409, 'component_gone', self::restoreFromBin($client, $names['A']));
    }

    public function test_what_is_not_in_the_right_state_is_refused(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        $dynamic = self::addPositionTo($names['group'], null, 2, 'component');
        $empty = self::addPositionTo($names['group'], null, 3);
        $client = self::adminClient();

        self::assertRefused(422, 'dynamic_position', self::bin($client, $dynamic));
        self::assertRefused(422, 'empty_position', self::bin($client, $empty));
        self::assertRefused(409, 'not_binned', self::restoreFromBin($client, $names['A']));
        self::bin($client, $names['A']);
        self::assertRefused(409, 'already_binned', self::bin($client, $names['A']));
        self::assertSame(404, self::bin($client, '/_/component_positions/00000000-0000-4000-8000-000000000000')->getStatusCode());
    }

    public function test_a_patch_never_takes_a_position_out_of_the_bin_or_puts_one_in(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        $client = self::adminClient();
        self::bin($client, $names['A']);

        self::assertSame(422, self::requestJsonLd($client, 'PATCH', $names['A'], ['componentGroup' => $names['group']])->getStatusCode());
        self::assertSame(422, self::requestJsonLd($client, 'PATCH', $names['A'], ['deletedAt' => null, 'deletedFrom' => null])->getStatusCode());
        self::assertTrue(self::storedPosition($names['A'])->isBinned());

        self::assertSame(422, self::requestJsonLd($client, 'PATCH', $names['B'], ['componentGroup' => null])->getStatusCode());
        self::requestJsonLd($client, 'PATCH', $names['B'], ['deletedAt' => '2020-01-01T00:00:00Z', 'deletedFrom' => $names['group']]);
        $stored = self::storedPosition($names['B']);
        self::assertSame([false, null], [$stored->isBinned(), $stored->getDeletedFrom()]);
    }

    public function test_a_component_in_three_places_makes_three_bin_items_and_each_restore_brings_back_only_its_own(): void
    {
        $component = new DummyComponent();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($component): void {
            foreach (['one', 'two', 'three'] as $page) {
                self::addPage($cwa, $page, $component);
            }
        });
        $positions = array_map(static fn (string $page): string => self::positionOnPage($component, $page), ['one', 'two', 'three']);
        $client = self::adminClient();

        foreach ($positions as $index => $position) {
            self::assertSame(200, self::bin($client, $position)->getStatusCode());
            $listed = array_column(self::binned($client)['entries'], 'position');
            sort($listed);
            $expected = \array_slice($positions, 0, $index + 1);
            sort($expected);
            self::assertSame($expected, $listed);
            self::assertResourceExists(self::iriOf($component));
        }

        self::assertSame(200, self::restoreFromBin($client, $positions[1])->getStatusCode());

        self::assertSame([true, false, true], array_map(static fn (string $position): bool => self::storedPosition($position)->isBinned(), $positions));
        self::assertSame(2, self::binned($client)['totalItems']);
        self::assertSame([200], self::anonymousStatuses($component));
    }

    public function test_only_an_account_that_can_publish_may_bin_restore_or_list(): void
    {
        $names = self::createGroupWithPositions('A0 B1');
        self::bin(self::adminClient(), $names['B']);

        $callers = ['anonymous' => [401, null], 'ROLE_USER' => [403, null], 'ROLE_CMS_EDITOR' => [403, 'publish_permission_live_change'], 'ROLE_CMS_ADMIN' => [200, null]];
        foreach ($callers as $role => [$status, $reason]) {
            static::rebootKernel();
            $client = static::createClient();
            if ('anonymous' !== $role) {
                self::loginWithRoles($client, [$role], strtolower($role), strtolower($role) . '@example.com');
            }
            self::assertSame($status, $client->request('GET', '/_/component_bin')->getStatusCode(), $role);
            foreach ([self::bin($client, $names['A']), self::restoreFromBin($client, $names['B'])] as $response) {
                self::assertSame($status, $response->getStatusCode(), $role);
                if (null !== $reason) {
                    self::assertSame($reason, $response->toArray(false)['reason']);
                }
            }
        }
    }

    public function test_versions_and_collaboration_states_are_untouched_and_if_match_is_not_needed(): void
    {
        $names = self::createGroupWithPositions('A0');
        $client = self::adminClient();
        $component = self::iriOf(self::storedPosition($names['A'])->component);
        $state = self::requestJsonLd($client, 'POST', '/_/collaboration_states', ['component' => $component, 'field' => 'html', 'state' => base64_encode('state'), 'htmlHash' => 'hash', 'forVersion' => 1])->toArray(false);
        $version = self::versionOf($client, $component);

        self::bin($client, $names['A']);
        self::assertSame($version, self::versionOf($client, $component));
        self::assertSame($state['@id'], self::requestJsonLd($client, 'GET', $state['@id'])->toArray()['@id']);
        self::restoreFromBin($client, $names['A']);
        self::assertSame($version, self::versionOf($client, $component));
        self::assertSame($state['state'], self::requestJsonLd($client, 'GET', $state['@id'])->toArray()['state']);
    }

    private static function versionOf(Client $client, string $iri): int
    {
        return self::requestJsonLd($client, 'GET', $iri)->toArray()['_metadata']['version'];
    }

    private static function assertRefused(int $status, string $reason, ResponseInterface $response): void
    {
        self::assertSame([$status, $reason, $status], [$response->getStatusCode(), $response->toArray(false)['reason'] ?? null, $response->toArray(false)['status'] ?? null], $response->getContent(false));
        self::assertNotSame('', $response->toArray(false)['detail']);
        self::assertSame('application/problem+json', $response->getHeaders(false)['content-type'][0]);
        self::assertStringContainsString('no-store', $response->getHeaders(false)['cache-control'][0]);
    }
}
