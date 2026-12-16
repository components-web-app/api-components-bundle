<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Sso;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\ProviderInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\SsoProvidersStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Sso\SsoIdentity;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoUserProviders;
use Silverback\ApiComponentsBundle\Repository\Sso\SsoIdentityRepository;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;

#[CoversClass(SsoUserProviders::class)]
#[CoversClass(SsoIdentityRepository::class)]
#[CoversClass(SsoProvidersStateProvider::class)]
final class SsoUserProvidersTest extends TestCase
{
    use SsoHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpSso();
    }

    public function test_a_prefetch_answers_every_user_of_a_page_from_one_query(): void
    {
        $both = $this->persistUser('both');
        $this->link($both, 'google', 'g');
        $this->link($both, 'github', 'h');
        $plain = $this->persistUser('plain');
        $providers = new SsoUserProviders(new SsoIdentityRepository(AttemptCounterDatabase::registry($this->entityManager)));

        $providers->prefetch([$both, $plain, 'not a user']);
        $this->unlinkAll($both);

        self::assertSame(['github', 'google'], $providers->of($both));
        self::assertSame([], $providers->of($plain));
        $providers->reset();
        self::assertSame([], $providers->of($both));
    }

    public function test_a_user_already_prefetched_is_not_looked_up_again(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $providers = new SsoUserProviders(new SsoIdentityRepository(AttemptCounterDatabase::registry($this->entityManager)));
        $providers->prefetch([$user]);
        $this->unlinkAll($user);

        $providers->prefetch([$user]);

        self::assertSame(['google'], $providers->of($user));
    }

    public function test_without_a_prefetch_each_user_is_looked_up_once(): void
    {
        $user = $this->persistUser();
        $this->link($user);
        $providers = new SsoUserProviders(new SsoIdentityRepository(AttemptCounterDatabase::registry($this->entityManager)));

        self::assertSame(['google'], $providers->of($user));
        $this->unlinkAll($user);
        self::assertSame(['google'], $providers->of($user));
    }

    public function test_an_unsaved_user_has_no_providers(): void
    {
        self::assertSame([], (new SsoUserProviders(new SsoIdentityRepository(AttemptCounterDatabase::registry($this->entityManager))))->of(new User()));
    }

    public function test_only_a_user_collection_is_prefetched(): void
    {
        $user = $this->persistUser();
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn([$user]);

        foreach ([[new Get(class: User::class), false], [new GetCollection(class: Page::class), false], [new GetCollection(class: User::class), true]] as [$operation, $isPrefetched]) {
            $this->link($user);
            $providers = new SsoUserProviders(new SsoIdentityRepository(AttemptCounterDatabase::registry($this->entityManager)));
            self::assertSame([$user], (new SsoProvidersStateProvider($inner, $providers))->provide($operation));
            $this->unlinkAll($user);
            self::assertSame($isPrefetched ? ['google'] : [], $providers->of($user));
        }
    }

    private function unlinkAll(User $user): void
    {
        $this->entityManager->createQuery(\sprintf('DELETE FROM %s i WHERE i.user = :user', SsoIdentity::class))->setParameter('user', $user->getId(), 'uuid')->execute();
    }
}
