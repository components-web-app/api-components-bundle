<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Validator\Constraints;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class PasswordPolicyValidator extends ConstraintValidator
{
    public const string RANGE_URL = 'https://api.pwnedpasswords.com/range/';
    public const array REQUEST_OPTIONS = ['timeout' => 2, 'max_duration' => 3];

    public function __construct(
        private readonly int $minLength,
        private readonly bool $notCompromised,
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof PasswordPolicy) {
            throw new UnexpectedTypeException($constraint, PasswordPolicy::class);
        }
        if (null === $value || '' === $value) {
            return;
        }
        $groups = [$this->context->getGroup()];
        $validator = $this->context->getValidator()->inContext($this->context);
        $before = $this->context->getViolations()->count();
        $validator->validate($value, new Length(min: $this->minLength, max: PasswordPolicy::MAX_LENGTH, minMessage: PasswordPolicy::TOO_SHORT_MESSAGE, maxMessage: PasswordPolicy::TOO_LONG_MESSAGE, groups: $groups));
        if (!$this->notCompromised || null === $this->httpClient || !\is_string($value) || $this->context->getViolations()->count() > $before || $this->isValidateOnly()) {
            return;
        }
        try {
            $breached = $this->isBreached($value);
        } catch (ExceptionInterface $exception) {
            $this->logger?->warning('The breached password check could not be made, so the password was accepted ({exception}).', ['exception' => $exception::class]);

            return;
        }
        if ($breached) {
            $this->context->buildViolation((new NotCompromisedPassword())->message)
                ->setCode(NotCompromisedPassword::COMPROMISED_PASSWORD_ERROR)
                ->addViolation();
        }
    }

    private function isValidateOnly(): bool
    {
        $request = $this->requestStack?->getCurrentRequest();

        return null !== $request && $request->isMethod('PATCH') && Form::class === $request->attributes->get('_api_resource_class');
    }

    private function isBreached(#[\SensitiveParameter] string $password): bool
    {
        $hash = strtoupper(sha1($password));
        $response = $this->httpClient->request('GET', self::RANGE_URL . substr($hash, 0, 5), ['headers' => ['Add-Padding' => 'true']] + self::REQUEST_OPTIONS);
        foreach (explode("\n", $response->getContent()) as $line) {
            [$suffix, $count] = explode(':', trim($line)) + [1 => '0'];
            if (substr($hash, 5) === $suffix && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }
}
