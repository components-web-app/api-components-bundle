<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Form;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Event\FormSuccessEvent;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\Helper\Timestamped\TimestampedDataPersister;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\AccountChangeFactor;
use Silverback\ApiComponentsBundle\Helper\User\UserDataProcessor;
use Silverback\ApiComponentsBundle\Helper\User\UserWriteNotifier;
use Silverback\ApiComponentsBundle\Model\Form\FormView;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UserNormalizer;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;
use Symfony\Component\Form\FormError;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
abstract class EntityPersistFormListener implements FormSuccessEventListenerInterface
{
    use ClassMetadataTrait;

    private ?TimestampedAttributeReader $timestampedAnnotationReader;
    private ?TimestampedDataPersister $timestampedDataPersister;
    private ?UserWriteNotifier $userWriteNotifier;
    private ?NormalizerInterface $normalizer;
    private DenormalizerInterface $denormalizer;
    private ?UserDataProcessor $userDataProcessor;
    private ?AccountChangeFactor $accountChangeFactor = null;
    private string $formType;
    private string $dataClass;
    private bool $returnFormDataOnSuccess;

    public function __construct(string $formType, string $dataClass, bool $returnFormDataOnSuccess = true)
    {
        $this->formType = $formType;
        $this->dataClass = $dataClass;
        $this->returnFormDataOnSuccess = $returnFormDataOnSuccess;
    }

    public function init(
        ManagerRegistry $registry,
        TimestampedAttributeReader $timestampedAnnotationReader,
        TimestampedDataPersister $timestampedDataPersister,
        UserWriteNotifier $userWriteNotifier,
        NormalizerInterface $normalizer,
        UserDataProcessor $userDataProcessor,
        ?AccountChangeFactor $accountChangeFactor = null,
    ): void {
        if (!$normalizer instanceof DenormalizerInterface) {
            throw new InvalidArgumentException(\sprintf('$normalizer must also implement %s', DenormalizerInterface::class));
        }
        $this->initRegistry($registry);
        $this->timestampedAnnotationReader = $timestampedAnnotationReader;
        $this->timestampedDataPersister = $timestampedDataPersister;
        $this->userWriteNotifier = $userWriteNotifier;
        $this->normalizer = $normalizer;
        $this->denormalizer = $normalizer;
        $this->userDataProcessor = $userDataProcessor;
        $this->accountChangeFactor = $accountChangeFactor;
    }

    public function __invoke(FormSuccessEvent $event): void
    {
        if (
            $this->formType !== $event->getForm()->formType
            || !is_a($data = $event->getFormData(), $this->dataClass, true)
        ) {
            return;
        }

        if ($data instanceof AbstractUser && null !== ($violation = $this->accountChangeFactor?->spend($data))) {
            $symfonyForm = $event->getForm()->formView->getForm();
            $field = $symfonyForm->has(ProblemResponses::CODE_PROPERTY) ? $symfonyForm->get(ProblemResponses::CODE_PROPERTY) : $symfonyForm;
            $field->addError(new FormError((string) $violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), null, $violation));
            $event->getForm()->formView = new FormView($symfonyForm);

            return;
        }

        if ($this->timestampedAnnotationReader->isConfigured($data)) {
            $this->timestampedDataPersister->persistTimestampedFields($data, true);
        }

        $entityManager = $this->registry->getManagerForClass($this->dataClass);
        if (!$entityManager) {
            throw new InvalidArgumentException(\sprintf('Could not find entity manager for %s', $this->dataClass));
        }

        if ($data instanceof AbstractUser) {
            if (!$entityManager instanceof EntityManagerInterface) {
                throw new InvalidArgumentException(\sprintf('The manager for %s must be a Doctrine ORM entity manager to compare the user with its original data', $this->dataClass));
            }
            $uow = $entityManager->getUnitOfWork();
            $oldData = $uow->getOriginalEntityData($data);
            $oldUser = null;
            if (\count($oldData)) {
                $normalized = $this->normalizer->normalize($oldData);
                $oldUser = $this->denormalizer->denormalize($normalized, $data::class, null, [
                    UserNormalizer::ALREADY_CALLED => true,
                ]);
            }

            $this->userDataProcessor->processChanges($data, $oldUser);
            $this->userDataProcessor->hashPassword($data);
            $this->userWriteNotifier->notify($data, $oldUser);
        }

        $entityManager->persist($data);
        $entityManager->flush();

        if ($this->returnFormDataOnSuccess) {
            $event->result = $data;
        }
    }
}
