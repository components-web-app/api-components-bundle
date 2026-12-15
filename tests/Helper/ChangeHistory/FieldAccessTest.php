<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\ChangeHistory;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\ChangeHistory\FieldAccess;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class FieldAccessTest extends TestCase
{
    use ChangeHistoryDatabaseTrait;

    protected function setUp(): void
    {
        $this->setUpChangeHistoryDatabase();
    }

    public function test_a_field_is_denied_unless_every_expression_of_its_own_security_grants_the_caller(): void
    {
        $secured = [
            'html' => ['security' => "is_granted('ROLE_READER')", 'securityPostDenormalize' => "is_granted('ROLE_WRITER')"],
            'uiClassNames' => ['security' => "is_granted('ROLE_READER')"],
        ];
        $fields = ['uiComponent', 'uiClassNames', 'html', 'notAField'];

        self::assertSame(['uiClassNames', 'html'], $this->fieldAccess($secured)->denied(DummyHtmlContent::class, $fields));
        self::assertSame(['html'], $this->fieldAccess($secured, ['ROLE_READER'])->denied(DummyHtmlContent::class, $fields));
        self::assertSame(['uiClassNames', 'html'], $this->fieldAccess($secured, ['ROLE_WRITER'])->denied(DummyHtmlContent::class, $fields));
        self::assertSame([], $this->fieldAccess($secured, ['ROLE_READER', 'ROLE_WRITER'])->denied(DummyHtmlContent::class, $fields));
    }

    public function test_every_field_of_a_class_that_no_longer_exists_is_denied(): void
    {
        self::assertSame(['x', 'y'], $this->fieldAccess([], ['ROLE_READER'])->denied('App\Entity\Removed', ['x', 'y']));
    }

    public function test_an_expression_about_the_object_or_one_that_fails_is_a_denial(): void
    {
        $asked = [];
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')->willReturnCallback(static function (mixed $attribute) use (&$asked): bool {
            $asked[] = $attribute instanceof Expression ? (string) $attribute : $attribute;

            return 'fails' === (string) $attribute ? throw new \RuntimeException('Unknown variable') : true;
        });
        $secured = [
            'html' => ['security' => 'is_granted("ROLE_READER", object)'],
            'uiClassNames' => ['security' => 'subject.isPublic()'],
            'uiComponent' => ['security' => 'fails'],
        ];
        $access = new FieldAccess($this->recordedFields([], $secured), $authorizationChecker);

        self::assertSame(['uiComponent', 'uiClassNames', 'html'], $access->denied(DummyHtmlContent::class, ['uiComponent', 'uiClassNames', 'html']));
        self::assertSame(['fails'], $asked);
        self::assertSame(['html'], (new FieldAccess($this->recordedFields([], ['html' => ['security' => 'previous_object == null']]), $authorizationChecker))->denied(DummyHtmlContent::class, ['html']));
        self::assertSame(['fails'], $asked);
    }
}
