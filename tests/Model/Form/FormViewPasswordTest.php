<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Model\Form;

use Cwa\ApiBundle\Model\Form\FormView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Forms;

final class FormViewPasswordTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(FormBuilderInterface<mixed>): mixed, mixed}>
     */
    public static function providePasswordFields(): iterable
    {
        $repeated = ['type' => PasswordType::class];
        yield 'a password' => [static fn (FormBuilderInterface $form) => $form->add('field', PasswordType::class), 'typed-1'];
        yield 'a repeated password' => [static fn (FormBuilderInterface $form) => $form->add('field', RepeatedType::class, $repeated), ['first' => 'typed-1', 'second' => 'typed-1']];
        yield 'a repeated password that does not match' => [static fn (FormBuilderInterface $form) => $form->add('field', RepeatedType::class, $repeated), ['first' => 'typed-1', 'second' => 'typed-2']];
        yield 'a password in a nested form' => [static fn (FormBuilderInterface $form) => $form->add($form->create('field', FormType::class)->add('inner', PasswordType::class)), ['inner' => 'typed-1']];
        yield 'a repeated password two forms down' => [static fn (FormBuilderInterface $form) => $form->add($form->create('field', FormType::class)->add($form->create('deeper', FormType::class)->add('inner', RepeatedType::class, $repeated))), ['deeper' => ['inner' => ['first' => 'typed-1', 'second' => 'typed-2']]]];
        yield 'a list of passwords' => [static fn (FormBuilderInterface $form) => $form->add('field', CollectionType::class, ['entry_type' => PasswordType::class, 'allow_add' => true]), ['typed-1', 'typed-2']];
    }

    /**
     * @param \Closure(FormBuilderInterface<mixed>): mixed $build
     */
    #[DataProvider('providePasswordFields')]
    public function test_a_typed_password_is_in_no_value_of_the_view(\Closure $build, mixed $submitted): void
    {
        $builder = Forms::createFormFactory()->createNamedBuilder('form', FormType::class);
        $build($builder);
        $form = $builder->getForm()->submit(['field' => $submitted]);

        self::assertStringNotContainsString('typed-', json_encode(self::values(new FormView($form)), \JSON_THROW_ON_ERROR));
    }

    public function test_a_repeated_field_that_is_not_a_password_and_the_fields_beside_one_keep_their_values(): void
    {
        $form = Forms::createFormFactory()->createNamedBuilder('form', FormType::class)
            ->add('email', RepeatedType::class, ['type' => TextType::class])
            ->add('password', PasswordType::class)
            ->add('name', TextType::class)
            ->getForm()
            ->submit(['email' => ['first' => 'a', 'second' => 'b'], 'password' => 'typed-1', 'name' => 'c']);

        $values = self::values(new FormView($form));

        self::assertSame(['first' => 'a', 'second' => 'b'], $values['form[email]']);
        self::assertSame(['a', 'b', 'c', ''], [$values['form[email][first]'], $values['form[email][second]'], $values['form[name]'], $values['form[password]']]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function values(FormView $view): array
    {
        $values = [$view->getVars()['full_name'] => $view->getVars()['value'] ?? null];
        foreach ($view->getChildren() as $child) {
            $values += self::values($child);
        }

        return $values;
    }
}
