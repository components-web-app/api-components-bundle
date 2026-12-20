<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Security\Voter;

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Security\Voter\ComponentPositionVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class ComponentPositionVoterTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, bool, int}>
     */
    public static function provideReaders(): iterable
    {
        yield 'a placed position, anyone' => [false, false, VoterInterface::ACCESS_GRANTED];
        yield 'a binned position, anyone' => [true, false, VoterInterface::ACCESS_DENIED];
        yield 'a binned position, who may edit drafts' => [true, true, VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('provideReaders')]
    public function test_a_binned_position_is_denied_never_abstained_from(bool $binned, bool $mayEditDrafts, int $expected): void
    {
        $position = new ComponentPosition();
        $position->componentGroup = new ComponentGroup();
        if ($binned) {
            $position->bin(new \DateTimeImmutable());
        }

        self::assertSame($expected, $this->voter($mayEditDrafts)->vote(new NullToken(), $position, [ComponentPositionVoter::READ_POSITION]));
    }

    public function test_anything_else_is_left_to_the_other_voters(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter(true)->vote(new NullToken(), new ComponentGroup(), [ComponentPositionVoter::READ_POSITION]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter(true)->vote(new NullToken(), new ComponentPosition(), ['read_component']));
    }

    private function voter(bool $mayEditDrafts): ComponentPositionVoter
    {
        $checker = $this->createStub(PublishableStatusChecker::class);
        $checker->method('isGranted')->willReturn($mayEditDrafts);

        return new ComponentPositionVoter($checker);
    }
}
