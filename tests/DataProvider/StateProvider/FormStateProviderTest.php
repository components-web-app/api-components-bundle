<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\DataProvider\StateProvider\FormStateProvider;
use Cwa\ApiBundle\Entity\Component\Form;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FormStateProviderTest extends TestCase
{
    public function test_an_identifier_that_is_not_a_uuid_or_password_reset_is_not_found(): void
    {
        $default = $this->createMock(ProviderInterface::class);
        $default->expects(self::never())->method('provide');

        $this->expectException(NotFoundHttpException::class);
        (new FormStateProvider($default))->provide(new Get(), ['id' => 'not-a-uuid']);
    }

    public function test_a_uuid_no_form_has_is_not_found(): void
    {
        $default = $this->createStub(ProviderInterface::class);
        $default->method('provide')->willReturn(null);

        $this->expectException(NotFoundHttpException::class);
        (new FormStateProvider($default))->provide(new Get(), ['id' => Uuid::uuid4()]);
    }

    public function test_a_stored_form_is_returned(): void
    {
        $form = new Form();
        $default = $this->createStub(ProviderInterface::class);
        $default->method('provide')->willReturn($form);

        self::assertSame($form, (new FormStateProvider($default))->provide(new Get(), ['id' => Uuid::uuid4()]));
    }
}
