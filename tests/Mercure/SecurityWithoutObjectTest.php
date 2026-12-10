<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mercure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Mercure\SecurityWithoutObject;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationCredentialsNotFoundException;

final class SecurityWithoutObjectTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, bool|\Throwable>, ?bool, list<string>}>
     */
    public static function expressions(): iterable
    {
        yield 'a granted expression with no object, evaluated as written' => ["is_granted('ROLE_A')", ["is_granted('ROLE_A')" => true], true, ["is_granted('ROLE_A')"]];
        yield 'a refused expression with no object' => ["is_granted('ROLE_A')", ["is_granted('ROLE_A')" => false], false, ["is_granted('ROLE_A')"]];
        yield 'an expression with no object that throws' => ['user.missing()', ['user.missing()' => new \RuntimeException('broken')], false, ['user.missing()']];
        yield 'an expression with no token' => ["is_granted('ROLE_A')", ["is_granted('ROLE_A')" => new AuthenticationCredentialsNotFoundException()], false, ["is_granted('ROLE_A')"]];
        yield 'an expression that does not parse' => ['is_granted(', [], false, []];
        yield 'the object' => ["is_granted('view', object)", [], null, []];
        yield 'the subject' => ['subject.owner == user', [], null, []];
        yield 'the previous object' => ['previous_object.owner == user', [], null, []];
        yield 'a refused part and the object' => ["is_granted('ROLE_A') and object.owner == user", ['is_granted("ROLE_A")' => false], false, ['is_granted("ROLE_A")']];
        yield 'a granted part and the object' => ["is_granted('ROLE_A') and object.owner == user", ['is_granted("ROLE_A")' => true], null, ['is_granted("ROLE_A")']];
        yield 'the object and a refused part' => ["object.owner == user && is_granted('ROLE_A')", ['is_granted("ROLE_A")' => false], false, ['is_granted("ROLE_A")']];
        yield 'the object and a granted part' => ["object.owner == user && is_granted('ROLE_A')", ['is_granted("ROLE_A")' => true], null, ['is_granted("ROLE_A")']];
        yield 'a granted part or the object' => ["is_granted('ROLE_A') or object.owner == user", ['is_granted("ROLE_A")' => true], true, ['is_granted("ROLE_A")']];
        yield 'a refused part or the object' => ["is_granted('ROLE_A') or object.owner == user", ['is_granted("ROLE_A")' => false], null, ['is_granted("ROLE_A")']];
        yield 'the object or a granted part' => ["object.owner == user || is_granted('ROLE_A')", ['is_granted("ROLE_A")' => true], true, ['is_granted("ROLE_A")']];
        yield 'the object or a refused part' => ["object.owner == user || is_granted('ROLE_A')", ['is_granted("ROLE_A")' => false], null, ['is_granted("ROLE_A")']];
        yield 'two granted parts or the object' => ["(is_granted('ROLE_A') and is_granted('ROLE_B')) or object.owner == user", ['is_granted("ROLE_A")' => true, 'is_granted("ROLE_B")' => true], true, ['is_granted("ROLE_A")', 'is_granted("ROLE_B")']];
        yield 'two refused parts and the object' => ["(is_granted('ROLE_A') or is_granted('ROLE_B')) and object.owner == user", ['is_granted("ROLE_A")' => false, 'is_granted("ROLE_B")' => false], false, ['is_granted("ROLE_A")', 'is_granted("ROLE_B")']];
        yield 'not a refused part and the object' => ["not (is_granted('ROLE_A') and object.owner == user)", ['is_granted("ROLE_A")' => false], true, ['is_granted("ROLE_A")']];
        yield 'not a granted part or the object' => ["!(is_granted('ROLE_A') or object.owner == user)", ['is_granted("ROLE_A")' => true], false, ['is_granted("ROLE_A")']];
        yield 'not the object' => ['not object.public', [], null, []];
        yield 'the object or a negative number' => ['object.owner == user or -1', ['(- 1)' => true], true, ['(- 1)']];
        yield 'a part that throws and the object' => ['user.missing() and object.owner == user', ['user.missing()' => new \RuntimeException('broken')], false, ['user.missing()']];
        yield 'not a part that throws and the object' => ['not (user.missing() and object.owner == user)', ['user.missing()' => new \RuntimeException('broken')], false, ['user.missing()']];
    }

    /**
     * @param array<string, bool|\Throwable> $answers
     * @param list<string>                   $evaluated
     */
    #[DataProvider('expressions')]
    public function test_an_expression_is_decided_only_where_no_object_could_change_it(string $security, array $answers, ?bool $expected, array $evaluated): void
    {
        $checker = new class($answers) implements AuthorizationCheckerInterface {
            /** @var list<string> */
            public array $evaluated = [];

            /**
             * @param array<string, bool|\Throwable> $answers
             */
            public function __construct(private readonly array $answers)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null, mixed $accessDecision = null): bool
            {
                \assert($attribute instanceof Expression && null === $subject);
                $this->evaluated[] = (string) $attribute;
                $answer = $this->answers[(string) $attribute] ?? false;
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }
        };

        self::assertSame($expected, new SecurityWithoutObject($checker)->decide($security));
        self::assertSame($evaluated, $checker->evaluated);
    }
}
