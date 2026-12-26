<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Validator\Constraints;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class CollaborationStatesWrittenValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof CollaborationStatesWritten) {
            throw new UnexpectedTypeException($constraint, CollaborationStatesWritten::class);
        }
        $resource = $this->context->getObject();
        if (!\is_array($value) || [] === $value || !\is_object($resource)) {
            return;
        }
        $metadata = $this->registry->getManagerForClass($resource::class)?->getClassMetadata($resource::class);
        $written = $this->writtenFields();
        foreach (array_keys($value) as $field) {
            if (null !== $metadata && $metadata->hasField((string) $field) && \in_array((string) $field, $written, true)) {
                continue;
            }
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ field }}', (string) $field)
                ->atPath('[' . $field . ']')
                ->addViolation();
        }
    }

    /**
     * @return list<string>
     */
    private function writtenFields(): array
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            return [];
        }
        try {
            return array_map(strval(...), array_keys($request->toArray()));
        } catch (JsonException) {
            return [];
        }
    }
}
