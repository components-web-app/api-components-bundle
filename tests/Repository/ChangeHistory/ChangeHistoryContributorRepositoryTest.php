<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Repository\ChangeHistory;

use Cwa\ApiBundle\Helper\ChangeHistory\ChangeHistoryRecorder;
use Cwa\ApiBundle\Repository\ChangeHistory\ChangeHistoryContributorRepository;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Cwa\ApiBundle\Tests\Helper\ChangeHistory\ChangeHistoryDatabaseTrait;
use PHPUnit\Framework\TestCase;

final class ChangeHistoryContributorRepositoryTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    private ChangeHistoryContributorRepository $contributors;
    private User $bea;
    private User $cal;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
        $this->contributors = new ChangeHistoryContributorRepository($this->registry);
        $this->bea = $this->newUser('Bea');
        $this->cal = $this->newUser('cal');
        foreach (['/a', '/b'] as $index => $iri) {
            $this->writer()->write([['resourceIri' => $iri, 'resourceClass' => 'App\Component', 'kind' => ChangeHistoryRecorder::CREATE, 'label' => 'Label ' . $iri, 'before' => null, 'after' => []]], ['userId' => null, 'username' => null, 'agentId' => null, 'agentName' => null, 'contributors' => [['id' => (string) $this->bea->getId(), 'username' => 'Bea'], ['id' => (string) $this->cal->getId(), 'username' => 'cal']]], false);
            $this->clock->modify('+1 minute');
        }
    }

    public function test_a_users_contributions_are_found_newest_first_up_to_the_limit(): void
    {
        self::assertSame(['/b'], array_column($this->contributors->findByUser($this->bea, 1), 'resourceIri'));
        self::assertSame([['/b', 'Bea'], ['/a', 'Bea']], array_map(static fn (array $row): array => [$row['resourceIri'], $row['username']], $this->contributors->findByUser($this->bea, 10)));
        self::assertCount(2, $this->contributors->idsByUser($this->cal));
    }

    public function test_contributions_are_pseudonymised_by_id_or_by_name_ignoring_case(): void
    {
        $this->contributors->pseudonymise($this->contributors->idsByUser($this->cal), 'deleted-user-1');
        $this->contributors->pseudonymiseNamed([], 'nobody');
        $this->contributors->pseudonymiseNamed(['bea', 'unknown'], 'forgotten-user');

        self::assertSame(2, $this->contributors->countByUsername('deleted-user-1'));
        self::assertSame(2, $this->contributors->countByUsername('forgotten-user'));
        self::assertSame(0, $this->contributors->countByUsername('Bea'));
        self::assertSame(0, $this->contributors->countByUsername('nobody'));
    }

    private function newUser(string $username): User
    {
        $user = new User();
        $user->setUsername($username)->setEmailAddress($username . '@example.com')->setPassword('x');
        $user->setCreatedAt(new \DateTimeImmutable())->setModifiedAt(new \DateTime());
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
