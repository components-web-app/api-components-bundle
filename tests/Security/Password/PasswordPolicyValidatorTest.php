<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Password;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Silverback\ApiComponentsBundle\Security\Password\PasswordPolicy;
use Silverback\ApiComponentsBundle\Security\Password\PasswordPolicyValidator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class PasswordPolicyValidatorTest extends TestCase
{
    private static ?string $breached = null;

    /** @var list<string> */
    private array $requested = [];

    /** @var list<array{string, string}> */
    private array $logged = [];

    private bool $rangeServiceDown = false;

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function passwords(): iterable
    {
        yield 'eleven characters' => [str_repeat('a', 11), [Length::TOO_SHORT_ERROR]];
        yield 'twelve characters' => [str_repeat('a', 12), []];
        yield 'twelve multibyte characters' => [str_repeat('é', 12), []];
        yield '4096 characters' => [str_repeat('a', 4096), []];
        yield '4097 characters' => [str_repeat('a', 4097), [Length::TOO_LONG_ERROR]];
        yield 'a breached password' => [self::breached(), [NotCompromisedPassword::COMPROMISED_PASSWORD_ERROR]];
        yield 'a password listed with a padding count of zero' => ['padding ' . self::breached(), []];
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('passwords')]
    public function test_a_password_is_held_to_the_length_and_breach_rules(string $password, array $codes): void
    {
        self::assertSame($codes, $this->codes($this->validator(12, true)->validate($password, new PasswordPolicy())));
    }

    public function test_the_short_password_message_names_the_minimum(): void
    {
        $violations = $this->validator(14, true)->validate(str_repeat('a', 13), new PasswordPolicy());

        self::assertSame('Use at least 14 characters.', $violations[0]->getMessage());
        self::assertSame([], $this->codes($this->validator(14, true)->validate(str_repeat('a', 14), new PasswordPolicy())));
    }

    public function test_only_the_first_five_characters_of_the_hash_leave_the_server(): void
    {
        $this->validator(12, true)->validate(self::breached(), new PasswordPolicy());

        self::assertSame(['https://api.pwnedpasswords.com/range/' . substr(strtoupper(sha1(self::breached())), 0, 5)], $this->requested);
    }

    public function test_with_the_breach_check_off_nothing_is_requested_and_a_breached_password_passes(): void
    {
        self::assertSame([], $this->codes($this->validator(12, false)->validate(self::breached(), new PasswordPolicy())));
        self::assertSame([], $this->requested);
    }

    public function test_a_breach_check_that_fails_lets_the_password_through_and_logs_a_warning(): void
    {
        $this->rangeServiceDown = true;

        self::assertSame([], $this->codes($this->validator(12, true)->validate(self::breached(), new PasswordPolicy())));
        self::assertSame([['warning', 'The breached password check could not be made, so the password was accepted: {message}']], $this->logged);
    }

    public function test_a_short_password_is_not_sent_to_the_breach_check(): void
    {
        $this->validator(12, true)->validate('short', new PasswordPolicy());

        self::assertSame([], $this->requested);
    }

    public function test_null_and_an_empty_string_are_left_to_not_blank(): void
    {
        self::assertSame([], $this->codes($this->validator(12, true)->validate(null, new PasswordPolicy())));
        self::assertSame([], $this->codes($this->validator(12, true)->validate('', new PasswordPolicy())));
    }

    public function test_the_rules_run_in_the_group_the_constraint_is_validated_in(): void
    {
        $constraint = new PasswordPolicy(groups: ['User:password:create']);

        self::assertSame([Length::TOO_SHORT_ERROR], $this->codes($this->validator(12, true)->validate('short', $constraint, ['User:password:create'])));
    }

    /**
     * @return list<string>
     */
    private function codes(iterable $violations): array
    {
        $codes = [];
        foreach ($violations as $violation) {
            $codes[] = (string) $violation->getCode();
        }

        return $codes;
    }

    private function validator(int $minLength, bool $notCompromised): ValidatorInterface
    {
        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requested[] = $url;
            if ($this->rangeServiceDown) {
                return new MockResponse('', ['http_code' => 503]);
            }

            return new MockResponse(substr(strtoupper(sha1(self::breached())), 5) . ":3\r\n" . substr(strtoupper(sha1('padding ' . self::breached())), 5) . ":0\r\n0018A45C4D1DEF81644B54AB7F969B88D65:1");
        });
        $logger = new class($this->logged) extends AbstractLogger {
            /** @param list<array{string, string}> $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message];
            }
        };
        $policy = new PasswordPolicyValidator($minLength, $notCompromised, $client, $logger);
        $factory = new class($policy) extends ConstraintValidatorFactory {
            public function __construct(private readonly PasswordPolicyValidator $policy)
            {
                parent::__construct();
            }

            public function getInstance(Constraint $constraint): ConstraintValidatorInterface
            {
                return $constraint instanceof PasswordPolicy ? $this->policy : parent::getInstance($constraint);
            }
        };

        return Validation::createValidatorBuilder()->setConstraintValidatorFactory($factory)->getValidator();
    }

    private static function breached(): string
    {
        return self::$breached ??= bin2hex(random_bytes(10));
    }
}
