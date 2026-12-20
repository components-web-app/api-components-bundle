<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Timestamped;

use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyCustomTimestamped;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyTimestamped;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyTimestampedWithSerializationGroups;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUnguardedTimestamped;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\JsonTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\MercureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\SiteTrait;

final class TimestampedTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use JsonTrait;
    use MercureTrait;
    use ResourceTrait;
    use SiteTrait;

    private const string CREATED_AT = '2001-02-03T04:05:06+00:00';

    private const string OVERWRITE = '{"createdAt": "1970-01-01T00:00:00+00:00", "modifiedAt": "1970-01-01T00:00:00+00:00"}';

    public function test_a_new_timestamped_resource_can_be_created(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', '/dummy_timestampeds', '{}');

        self::assertResponseStatusCodeSame(201);
        self::assertJsonMatchesSchemaFile('timestamped.schema.json');
    }

    public function test_the_timestamped_fields_cannot_be_written(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $now = new \DateTimeImmutable();

        self::requestJsonLd($client, 'POST', '/dummy_timestampeds', '{"createdAt": "1970-01-01 00:00:00", "modifiedAt": "1970-01-01 00:00:00"}');

        self::assertResponseStatusCodeSame(201);
        self::assertJsonMatchesSchemaFile('timestamped.schema.json');
        self::assertJsonNodeIsNow('createdAt', $now);
        self::assertJsonNodeIsNow('modifiedAt', $now);
        $updates = self::mercureUpdatesInLastRequest();
        self::assertCount(1, $updates);
        self::assertArrayHasKey('createdAt', self::mercureUpdateData($updates[0]));
        self::assertArrayHasKey('modifiedAt', self::mercureUpdateData($updates[0]));
    }

    public function test_created_at_cannot_be_overwritten_with_a_patch_request(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $iri = self::persistCreatedAt(new DummyTimestamped());
        $now = new \DateTimeImmutable();

        self::requestJsonLd($client, 'PATCH', $iri, self::OVERWRITE);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('createdAt', self::CREATED_AT);
        self::assertJsonNodeIsNow('modifiedAt', $now);
    }

    public function test_created_at_cannot_be_overwritten_with_a_patch_request_on_a_resource_without_a_guarded_setter(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $iri = self::persistCreatedAt(new DummyUnguardedTimestamped());
        $now = new \DateTimeImmutable();

        self::requestJsonLd($client, 'PATCH', $iri, self::OVERWRITE);

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeSame('createdAt', self::CREATED_AT);
        self::assertJsonNodeIsNow('modifiedAt', $now);
    }

    public function test_a_resource_another_write_refers_to_keeps_its_dates(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $date = new \DateTimeImmutable('2020-01-02T03:04:05+00:00');
        $layout = self::newLayout('main');
        $template = self::newPage('template', true);
        $parent = self::newPage('parent');
        self::persistAndFlush($layout, $template, $parent);
        $manager = static::getContainer()->get('doctrine')->getManager();
        foreach ([Layout::class, Page::class] as $class) {
            $manager->createQuery(\sprintf('UPDATE %s resource SET resource.createdAt = :date, resource.modifiedAt = :date', $class))->setParameter('date', $date, 'datetime_immutable')->execute();
        }

        self::requestJsonLd($client, 'POST', '/_/pages', ['reference' => 'child', 'layout' => self::iriOf($layout), 'uiComponent' => 'Primary', 'isTemplate' => false, 'parentPage' => self::iriOf($parent)]);
        self::assertResponseStatusCodeSame(201);
        self::requestJsonLd($client, 'POST', '/page_data/page_data_with_components', ['title' => 'Entry', 'page' => self::iriOf($template)]);
        self::assertResponseStatusCodeSame(201);

        foreach ([$layout, $template, $parent] as $resource) {
            $stored = self::findByIri(self::iriOf($resource));
            self::assertSame([$date->getTimestamp(), $date->getTimestamp()], [$stored->getCreatedAt()->getTimestamp(), $stored->getModifiedAt()->getTimestamp()], self::iriOf($resource));
        }
    }

    public function test_custom_timestamped_fields_can_be_used(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $now = new \DateTimeImmutable();
        $resource = new DummyCustomTimestamped();
        self::persistAndFlush($resource);

        self::requestJsonLd($client, 'GET', self::iriOf($resource));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeIsNow('customCreatedAt', $now);
        self::assertJsonNodeIsNow('customModifiedAt', $now);
    }

    public function test_timestamped_fields_are_serialized_on_a_resource_with_serialization_groups(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $now = new \DateTimeImmutable();
        $resource = new DummyTimestampedWithSerializationGroups();
        self::persistAndFlush($resource);

        self::requestJsonLd($client, 'GET', self::iriOf($resource));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonNodeIsNow('createdAt', $now);
        self::assertJsonNodeIsNow('modifiedAt', $now);
    }

    private static function persistCreatedAt(DummyTimestamped|DummyUnguardedTimestamped $resource): string
    {
        $resource->createdAt = new \DateTimeImmutable(self::CREATED_AT);
        $resource->modifiedAt = new \DateTime(self::CREATED_AT);
        $manager = static::getEntityManager();
        $manager->persist($resource);
        $manager->flush();
        static::rebootKernel();

        return self::iriOf($resource);
    }
}
