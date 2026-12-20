<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Validator\Constraints;

use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Validator\Constraints\AddedComponentPositions;
use Cwa\ApiBundle\Validator\Constraints\AddedComponentPositionsValidator;
use Cwa\ApiBundle\Validator\Constraints\ComponentPosition as ComponentPositionConstraint;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<AddedComponentPositionsValidator>
 */
class AddedComponentPositionsValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): ConstraintValidatorInterface
    {
        return new AddedComponentPositionsValidator();
    }

    public function test_a_position_added_to_a_group_is_validated_at_its_index(): void
    {
        $group = new ComponentGroup();
        $kept = $this->position($group);
        $group->addComponentPosition($kept);
        $added = $this->position($group);

        $this->expectValidateValueAt(0, '[1]', $added, [new ComponentPositionConstraint()]);

        $this->validator->validate([$kept, $added], new AddedComponentPositions());

        $this->assertNoViolation();
    }

    public function test_a_position_with_no_group_is_refused_on_its_group(): void
    {
        $this->validator->validate([new ComponentPosition()], new AddedComponentPositions());

        $this->buildViolation('This value should not be null.')->atPath('property.path[0].componentGroup')->setCode(NotNull::IS_NULL_ERROR)->assertRaised();
    }

    public function test_a_binned_position_is_not_validated(): void
    {
        $position = new ComponentPosition();
        $position->bin(new \DateTimeImmutable());

        $this->validator->validate([$position], new AddedComponentPositions());

        $this->assertNoViolation();
    }

    public function test_no_positions_validates_nothing(): void
    {
        $this->validator->validate(null, new AddedComponentPositions());

        $this->assertNoViolation();
    }

    private function position(ComponentGroup $group): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->componentGroup = $group;
        $position->component = new DummyComponent();

        return $position;
    }
}
