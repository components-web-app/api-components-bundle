<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GraphQl\Mutation;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\AccountChangeStepUpStateProcessor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\AccountChangeFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\HttpFoundation\RequestStack;

final class AccountChangeStepUpStateProcessorTest extends TestCase
{
    use TwoFactorHarnessTrait;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
    }

    public function test_the_factor_is_spent_before_the_write_and_a_second_use_of_it_refuses_the_write(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);
        $code = $this->code($secret);
        $user->setPlainPassword('a new password')->setOldPassword('password')->setTwoFactorCode($code);
        $operation = new Patch();
        $inner = $this->createMock(ProcessorInterface::class);
        $inner->expects(self::once())->method('process')
            ->with(self::callback(static fn (mixed $written): bool => $written === $user && $user->getTwoFactorLastTotpStep() > 1), $operation, ['id' => 1], ['previous_data' => null])
            ->willReturn('written');
        $processor = $this->processor($inner);

        self::assertSame('written', $processor->process($user, $operation, ['id' => 1], ['previous_data' => null]));
        try {
            $processor->process($user, $operation, ['id' => 1], ['previous_data' => null]);
            self::fail('A factor used twice must refuse the second write.');
        } catch (ValidationException $exception) {
            $violation = $exception->getConstraintViolationList()->get(0);
            self::assertCount(1, $exception->getConstraintViolationList());
            self::assertSame([ProblemResponses::CODE_PROPERTY, ProblemResponses::codeMessage(['totp', 'recovery'], true), ProblemResponses::CODE_REQUIRED, ['hint' => 'totp,recovery'], $user, null], [$violation->getPropertyPath(), $violation->getMessage(), $violation->getCode(), $violation->getParameters(), $violation->getRoot(), $violation->getInvalidValue()]);
            self::assertSame([ProblemResponses::METHODS_PAYLOAD => ['totp', 'recovery']], $violation->getConstraint()?->payload);
        }
    }

    public function test_a_missing_factor_refuses_the_write(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password')->setOldPassword('password');
        $inner = $this->createMock(ProcessorInterface::class);
        $inner->expects(self::never())->method('process');

        $this->expectException(ValidationException::class);

        $this->processor($inner)->process($user, new Patch());
    }

    public function test_a_write_that_needs_no_step_up_is_passed_on(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setUsername('renamed');

        self::assertSame('written', $this->processor($this->inner())->process($user, new Patch()));
    }

    public function test_a_delete_a_write_that_is_not_http_and_other_data_are_passed_on_unchecked(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password');
        $processor = $this->processor($this->inner());

        self::assertSame('written', $processor->process($user, new Delete()));
        self::assertSame('written', $processor->process($user, new Mutation()));
        self::assertSame('written', $processor->process(new \stdClass(), new Patch()));
        self::assertSame(1, $user->getTwoFactorLastTotpStep());
    }

    private function processor(ProcessorInterface $inner): AccountChangeStepUpStateProcessor
    {
        return new AccountChangeStepUpStateProcessor($inner, new AccountChangeFactor(AttemptCounterDatabase::registry($this->entityManager), new StepUp($this->secondFactor, $this->requests, new RequestStack())));
    }

    private function inner(): ProcessorInterface
    {
        $inner = $this->createStub(ProcessorInterface::class);
        $inner->method('process')->willReturn('written');

        return $inner;
    }
}
