<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\EventListener\Form;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Event\FormSuccessEvent;
use Silverback\ApiComponentsBundle\EventListener\Form\EntityPersistFormListener;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\AccountChangeFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;
use Silverback\ApiComponentsBundle\Helper\User\UserWriteNotifier;
use Silverback\ApiComponentsBundle\Model\Form\FormView;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;
use Silverback\ApiComponentsBundle\Tests\Helper\TwoFactor\TwoFactorHarnessTrait;
use Silverback\ApiComponentsBundle\Tests\Security\AttemptCounterDatabase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;

class EntityPersistFormListenerTest extends TestCase
{
    use TwoFactorHarnessTrait;

    public function test_a_wrong_second_factor_is_a_form_error_on_its_field_and_nothing_is_persisted(): void
    {
        $this->setUpTwoFactor();
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setNewEmailAddress('new@example.com')->setTwoFactorCode('000000');
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('persist');
        $manager->expects(self::never())->method('flush');
        $event = $this->createEvent($user, true);

        $this->createListener(User::class, $manager, null, $this->accountChangeFactor())($event);

        $field = $event->getForm()->formView->getForm()->get(ProblemResponses::CODE_PROPERTY);
        self::assertNull($event->result);
        self::assertSame([ProblemResponses::codeMessage(['totp', 'recovery'], true)], array_map(static fn (FormError $error): string => $error->getMessage(), iterator_to_array($field->getErrors())));
        self::assertSame([ProblemResponses::CODE_REQUIRED], $event->getForm()->formView->getChildren()->get(0)?->getVars()['errorCodes']);
    }

    public function test_a_wrong_second_factor_is_a_form_error_on_the_form_without_a_field_for_it(): void
    {
        $this->setUpTwoFactor();
        [$user] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setNewEmailAddress('new@example.com');
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::never())->method('persist');
        $event = $this->createEvent($user);

        $this->createListener(User::class, $manager, null, $this->accountChangeFactor())($event);

        self::assertSame([ProblemResponses::codeMessage(['totp', 'recovery'], false)], array_map(static fn (FormError $error): string => $error->getMessage(), iterator_to_array($event->getForm()->formView->getForm()->getErrors())));
    }

    public function test_a_right_second_factor_is_spent_before_the_user_is_persisted(): void
    {
        $this->setUpTwoFactor();
        [$user, $secret] = $this->enrolledUser();
        $this->signInWithSession($user);
        $user->setNewEmailAddress('new@example.com')->setTwoFactorCode($this->code($secret));
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getOriginalEntityData')->willReturn([]);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getUnitOfWork')->willReturn($unitOfWork);
        $manager->expects(self::once())->method('persist')->with(self::callback(static fn (User $persisted): bool => $persisted->getTwoFactorLastTotpStep() > 1));
        $event = $this->createEvent($user, true);

        $this->createListener(User::class, $manager, null, $this->accountChangeFactor())($event);

        self::assertSame($user, $event->result);
    }

    public function test_a_user_cannot_be_compared_with_its_original_data_without_an_orm_entity_manager(): void
    {
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::never())->method('persist');
        $manager->expects(self::never())->method('flush');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The manager for %s must be a Doctrine ORM entity manager to compare the user with its original data', User::class));
        $this->createListener(User::class, $manager)($this->createEvent(new User('bob', 'bob@example.com')));
    }

    public function test_data_other_than_a_user_is_persisted_by_any_object_manager(): void
    {
        $data = new \ArrayObject();
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::once())->method('persist')->with($data);
        $manager->expects(self::once())->method('flush');

        $event = $this->createEvent($data);
        $this->createListener(\ArrayObject::class, $manager)($event);

        self::assertSame($data, $event->result);
    }

    public function test_a_users_new_password_is_hashed_before_the_user_is_persisted(): void
    {
        $user = new User('bob', 'bob@example.com');
        $user->setPassword('old')->setPlainPassword('new password');
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getOriginalEntityData')->willReturn([]);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getUnitOfWork')->willReturn($unitOfWork);
        $manager->expects(self::once())->method('persist')->with(self::callback(static fn (User $persisted): bool => 'hashed' === $persisted->getPassword() && null === $persisted->getPlainPassword()));
        $manager->expects(self::once())->method('flush');
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('hashed');
        $processor = new UserDataProcessor($hasher, $this->createStub(UserRepositoryInterface::class), $this->createStub(PasswordHasherFactoryInterface::class), true, false, false);

        $this->createListener(User::class, $manager, $processor)($this->createEvent($user));

        self::assertSame('hashed', $user->getPassword());
    }

    public function test_the_normalizer_must_also_denormalize(): void
    {
        $listener = new class('form_type', User::class) extends EntityPersistFormListener {
        };

        $this->expectException(InvalidArgumentException::class);
        $listener->init(
            $this->createStub(ManagerRegistry::class),
            new TimestampedAttributeReader($this->createStub(ManagerRegistry::class)),
            $this->createStub(TimestampedDataPersister::class),
            new UserWriteNotifier($this->createStub(UserMailer::class)),
            $this->createStub(NormalizerInterface::class),
            $this->createStub(UserDataProcessor::class),
        );
    }

    private function accountChangeFactor(): AccountChangeFactor
    {
        return new AccountChangeFactor(AttemptCounterDatabase::registry($this->entityManager), new StepUp($this->secondFactor, $this->requests, new RequestStack()));
    }

    private function createListener(string $dataClass, ObjectManager $manager, ?UserDataProcessor $userDataProcessor = null, ?AccountChangeFactor $accountChangeFactor = null): EntityPersistFormListener
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($manager);

        $listener = new class('form_type', $dataClass) extends EntityPersistFormListener {
        };
        $listener->init(
            $registry,
            new TimestampedAttributeReader($registry),
            $this->createStub(TimestampedDataPersister::class),
            new UserWriteNotifier($this->createStub(UserMailer::class)),
            new Serializer([], [new JsonEncoder()]),
            $userDataProcessor ?? $this->createStub(UserDataProcessor::class),
            $accountChangeFactor,
        );

        return $listener;
    }

    private function createEvent(object $data, bool $withCodeField = false): FormSuccessEvent
    {
        $symfonyForm = Forms::createFormFactory()->create(FormType::class, $data, ['data_class' => $data::class]);
        if ($withCodeField) {
            $symfonyForm->add(ProblemResponses::CODE_PROPERTY, TextType::class);
        }
        $form = new Form();
        $form->formType = 'form_type';
        $form->formView = new FormView($symfonyForm);

        return new FormSuccessEvent($form);
    }
}
