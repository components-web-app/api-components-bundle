<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Validator\Constraints;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\AccountChangeFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Command\InMemoryUserRepository;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Silverback\ApiComponentsBundle\Validator\Constraints\AccountChangeStepUp;
use Silverback\ApiComponentsBundle\Validator\Constraints\AccountChangeStepUpValidator;
use Silverback\ApiComponentsBundle\Validator\Constraints\UserPasswordValidator as BundleUserPasswordValidator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPasswordValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\ContainerConstraintValidatorFactory;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AccountChangeStepUpValidatorTest extends TestCase
{
    use TwoFactorHarnessTrait;

    private StepUp $stepUp;

    protected function setUp(): void
    {
        $this->setUpTwoFactor();
        $this->stepUp = new StepUp($this->secondFactor, $this->requests, new RequestStack());
    }

    public function test_your_own_new_password_needs_your_current_password_then_your_second_factor(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password');

        self::assertSame([['oldPassword', 'You have not entered your current password correctly. Please try again.', null]], $this->violations($user, null));
        $user->setOldPassword('wrong');
        self::assertSame([['oldPassword', 'You have not entered your current password correctly. Please try again.', null]], $this->violations($user, $this->code($secret)));
        $user->setOldPassword('password');
        self::assertSame([[ProblemResponses::CODE_PROPERTY, ProblemResponses::codeMessage(['totp', 'recovery'], false), ProblemResponses::CODE_REQUIRED]], $this->violations($user, null));
        self::assertSame([], $this->violations($user, '000000'));
        self::assertSame([], $this->violations($user, $this->code($secret)));
    }

    public function test_validation_checks_a_factor_is_given_and_never_spends_it(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password')->setOldPassword('password');
        $code = $this->code($secret);

        self::assertSame([], $this->violations($user, $code));
        self::assertSame([], $this->violations($user, $code));
        self::assertSame(1, $user->getTwoFactorLastTotpStep());
        self::assertNull((new AccountChangeFactor(AttemptCounterDatabase::registry($this->entityManager), $this->stepUp))->spend($user));
        self::assertGreaterThan(1, $user->getTwoFactorLastTotpStep());
    }

    public function test_the_code_is_asked_for_beside_violations_of_other_properties(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password')->setOldPassword('password')->setTwoFactorCode(null);

        $validator = $this->validator()->startContext($user);
        $validator->validate('', new NotBlank());
        $validator->validateProperty($user, 'twoFactorCode');

        self::assertSame(['', ProblemResponses::CODE_PROPERTY], array_map(static fn ($violation): string => $violation->getPropertyPath(), iterator_to_array($validator->getViolations())));
    }

    public function test_the_code_violation_names_the_methods_as_its_payload_and_hint(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('a new password')->setOldPassword('password');

        $violation = $this->validator()->validateProperty($user, 'twoFactorCode')->get(0);

        self::assertSame(['hint' => 'totp,recovery'], $violation->getParameters());
        self::assertSame([ProblemResponses::METHODS_PAYLOAD => ['totp', 'recovery']], $violation->getConstraint()?->payload);
        self::assertNull($violation->getInvalidValue());
        self::assertSame($user, $violation->getRoot());
    }

    public function test_your_own_email_address_needs_the_step_up_only_when_it_changes(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);

        self::assertSame([], $this->violations($user, null));
        $user->setEmailAddress('changed@example.com');
        self::assertSame(['oldPassword'], array_column($this->violations($user, null), 0));
    }

    public function test_your_own_new_password_without_two_factor_needs_your_current_password_and_no_second_factor(): void
    {
        $plain = $this->persistUser('plain');
        $this->signInWithSession($plain);
        $plain->setPlainPassword(bin2hex(random_bytes(8)));

        self::assertSame([['oldPassword', 'You have not entered your current password correctly. Please try again.', null]], $this->violations($plain, null));
        $plain->setOldPassword(bin2hex(random_bytes(8)));
        self::assertSame([['oldPassword', 'You have not entered your current password correctly. Please try again.', null]], $this->violations($plain, null));
    }

    public function test_your_own_email_address_without_two_factor_needs_no_step_up(): void
    {
        $plain = $this->persistUser('plain');
        $this->signInWithSession($plain);
        $plain->setEmailAddress('changed@example.com');

        self::assertSame([], $this->violations($plain, null));
    }

    public function test_no_step_up_for_another_user_or_without_a_session(): void
    {
        $plain = $this->persistUser('plain');
        $plain->setPlainPassword(bin2hex(random_bytes(8)));

        [$admin] = $this->enrolledUser('admin');
        $this->signInWithSession($admin);
        self::assertSame([], $this->violations($plain, null));

        [$user] = $this->enrolledUser();
        $user->setPlainPassword('a new password');
        $this->tokenStorage->setToken(null);
        self::assertSame([], $this->violations($user, null));
    }

    public function test_a_blank_new_password_needs_no_step_up(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setPlainPassword('');

        self::assertSame([], $this->violations($user, null));
    }

    public function test_a_new_email_address_needs_the_acting_users_second_factor_and_leaves_the_password_to_its_own_constraint(): void
    {
        $user = $this->persistUser();
        [$admin, $secret] = $this->enrolledUser('admin');
        $this->signInWithSession($admin);
        $user->setNewEmailAddress('');
        self::assertSame([], $this->violations($user, null));

        $user->setNewEmailAddress('new@example.com');
        self::assertSame([ProblemResponses::CODE_PROPERTY], array_column($this->violations($user, null), 0));
        self::assertSame([], $this->violations($user, $this->code($secret)));

        $this->entityManager->flush();
        self::assertSame([], $this->violations($user, null));
    }

    public function test_an_sso_only_user_changes_their_own_account_with_a_recent_sign_in_at_their_provider_then_their_second_factor(): void
    {
        [$user, $secret] = $this->enrolledUser();
        $user->setSsoOnly(true);
        $this->entityManager->flush();
        $this->signInWithSession($user);
        $user->setEmailAddress('changed@example.com')->setOldPassword('password');
        $validator = $this->validator(new BundleUserPasswordValidator($this->tokenStorage, $this->createStub(PasswordHasherFactoryInterface::class), new InMemoryUserRepository([$user]), $this->ssoProof));
        $user->setTwoFactorCode($this->code($secret));

        $refused = $validator->validateProperty($user, 'twoFactorCode')->get(0);
        $request = self::jsonRequest();
        $request->cookies->set(SsoProof::COOKIE, $this->ssoProof->issue($user, 'google')->getValue());
        $this->requestStack->push($request);
        $user->setOldPassword(null)->setTwoFactorCode(null);
        $noCode = $validator->validateProperty($user, 'twoFactorCode');
        $user->setTwoFactorCode($this->code($secret));

        self::assertSame(['oldPassword', SsoProof::MESSAGE, SsoProof::REQUIRED_CODE], [$refused->getPropertyPath(), $refused->getMessage(), $refused->getCode()]);
        self::assertSame([ProblemResponses::CODE_PROPERTY], array_map(static fn ($violation): string => $violation->getPropertyPath(), iterator_to_array($noCode)));
        self::assertCount(0, $validator->validateProperty($user, 'twoFactorCode'));
    }

    public function test_another_constraint_is_refused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        (new AccountChangeStepUpValidator(new AccountChangeFactor(AttemptCounterDatabase::registry($this->entityManager), $this->stepUp)))->validate(null, new NotBlank());
    }

    public function test_an_object_that_is_not_a_user_is_left_alone(): void
    {
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $object = new class {
            public mixed $twoFactorCode = null;
        };

        $violations = $this->validator()->validate($object->twoFactorCode, new AccountChangeStepUp());

        self::assertCount(0, $violations);
    }

    /**
     * @return list<array{string, string, string|null}>
     */
    private function violations(AbstractUser $user, mixed $code): array
    {
        $user->setTwoFactorCode($code);
        $result = [];
        foreach ($this->validator()->validateProperty($user, 'twoFactorCode') as $violation) {
            $result[] = [$violation->getPropertyPath(), (string) $violation->getMessage(), $violation->getCode()];
        }

        return array_map(static fn (array $violation): array => [$violation[0], $violation[1], ProblemResponses::CODE_REQUIRED === $violation[2] ? $violation[2] : null], $result);
    }

    private function validator(?ConstraintValidatorInterface $userPasswordValidator = null): ValidatorInterface
    {
        $hasher = $this->createStub(PasswordHasherInterface::class);
        $hasher->method('verify')->willReturnCallback(static fn (string $hash, string $password): bool => 'password' === $password);
        $hashers = $this->createStub(PasswordHasherFactoryInterface::class);
        $hashers->method('getPasswordHasher')->willReturn($hasher);
        $validators = new ServiceLocator([
            AccountChangeStepUpValidator::class => fn () => new AccountChangeStepUpValidator(new AccountChangeFactor(AttemptCounterDatabase::registry($this->entityManager), $this->stepUp)),
            'security.validator.user_password' => fn () => $userPasswordValidator ?? new UserPasswordValidator($this->tokenStorage, $hashers),
        ]);

        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ContainerConstraintValidatorFactory($validators))
            ->getValidator();
    }
}
