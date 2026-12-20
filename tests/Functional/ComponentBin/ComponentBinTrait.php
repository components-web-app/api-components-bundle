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
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Fixture\Builder\PageBuilder;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\ResourceTrait;
use Symfony\Contracts\HttpClient\ResponseInterface;

trait ComponentBinTrait
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use ResourceTrait;

    protected static function adminClient(): Client
    {
        $client = static::createClient();
        $name = 'admin' . bin2hex(random_bytes(4));
        self::loginWithRoles($client, ['ROLE_ADMIN'], $name, $name . '@example.com');

        return $client;
    }

    protected static function bin(Client $client, string $position): ResponseInterface
    {
        return $client->request('POST', $position . '/bin');
    }

    protected static function restoreFromBin(Client $client, string $position): ResponseInterface
    {
        return $client->request('POST', $position . '/restore');
    }

    /**
     * @return array<string, mixed>
     */
    protected static function binned(Client $client, int $page = 1): array
    {
        return $client->request('GET', '/_/component_bin?page=' . $page)->toArray();
    }

    protected static function body(ResponseInterface $response): string
    {
        return stripslashes($response->getContent(false));
    }

    protected static function buildPage(string $name, AbstractComponent ...$components): void
    {
        self::buildSite(static fn (CwaFixtureBuilder $cwa) => self::addPage($cwa, $name, ...$components));
    }

    protected static function addPage(CwaFixtureBuilder $cwa, string $name, AbstractComponent ...$components): PageBuilder
    {
        $cwa->layout('main', 'Primary');
        $page = $cwa->page($name, 'Primary', 'main', route: '/' . $name)->title($name);
        $group = $page->group('main');
        foreach ($components as $component) {
            $group->add($component);
        }

        return $page;
    }

    /**
     * @return list<string>
     */
    protected static function positionsOf(AbstractComponent $component): array
    {
        return array_map(self::iriOf(...), static::getEntityManager()->getRepository(ComponentPosition::class)->findBy(['component' => $component->getId()], ['id' => 'ASC']));
    }

    protected static function positionOnPage(AbstractComponent $component, string $page): string
    {
        $position = static::getEntityManager()->createQueryBuilder()
            ->select('position')
            ->from(ComponentPosition::class, 'position')
            ->join('position.componentGroup', 'componentGroup')
            ->join('componentGroup.pages', 'page')
            ->where('position.component = :component AND page.reference = :page')
            ->setParameter('component', $component->getId(), 'uuid')
            ->setParameter('page', $page)
            ->getQuery()
            ->getSingleResult();

        return self::iriOf($position);
    }

    protected static function binInDatabase(string $positionIri, string $at = 'now'): void
    {
        $position = self::findByIri($positionIri);
        self::assertInstanceOf(ComponentPosition::class, $position);
        $position->bin(new \DateTimeImmutable($at));
        static::getEntityManager()->flush();
        static::rebootKernel();
        HubStub::clearPublished();
    }

    protected static function storedPosition(string $iri): ComponentPosition
    {
        static::getEntityManager()->clear();
        $position = self::findByIri($iri);
        self::assertInstanceOf(ComponentPosition::class, $position);

        return $position;
    }

    /**
     * @return list<int>
     */
    protected static function anonymousStatuses(AbstractComponent|string ...$resources): array
    {
        $iris = array_map(static fn (AbstractComponent|string $resource): string => \is_string($resource) ? $resource : self::iriOf($resource), array_values($resources));
        static::rebootKernel();
        $client = static::createClient();

        return array_map(static fn (string $iri): int => self::requestJsonLd($client, 'GET', $iri)->getStatusCode(), $iris);
    }
}
