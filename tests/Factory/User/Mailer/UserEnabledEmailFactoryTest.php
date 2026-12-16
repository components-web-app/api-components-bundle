<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Factory\User\Mailer;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Factory\User\Mailer\UserEnabledEmailFactory;
use Cwa\ApiBundle\Helper\RefererUrlResolver;
use Cwa\ApiBundle\Helper\RelativeUrlPath;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mime\Address;

#[AllowMockObjectsWithoutExpectations]
class UserEnabledEmailFactoryTest extends AbstractFinalEmailFactoryTestCase
{
    public function test_skip_user_validation_if_disabled(): void
    {
        $factory = new UserEnabledEmailFactory($this->containerInterfaceMock, $this->eventDispatcherMock, 'subject', false);
        $this->assertNull(
            $factory->create(
                new class extends AbstractUser {
                }
            )
        );
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function provideLoginPaths(): iterable
    {
        yield 'a configured path' => ['/members/sign-in', '/members/sign-in'];
        yield 'no configured path' => [null, '/login'];
    }

    #[DataProvider('provideLoginPaths')]
    public function test_redirect_url_context_added_and_html_template_passed(?string $configuredPath, string $expectedPath): void
    {
        $user = new class extends AbstractUser {
        };
        $user
            ->setUsername('username')
            ->setEmailAddress('email@address.com');

        $factory = new UserEnabledEmailFactory($this->containerInterfaceMock, $this->eventDispatcherMock, 'subject', true, $configuredPath);

        $referrerUrlMock = $this->createMock(RefererUrlResolver::class);
        $referrerUrlMock
            ->expects(self::once())
            ->method('getAbsoluteUrl')
            ->with(RelativeUrlPath::fromConfiguration($expectedPath))
            ->willReturn('https://login');
        $this->assertCommonMockMethodsCalled(false, [[
            [RefererUrlResolver::class],
            $referrerUrlMock,
        ]]);

        $email = (new TemplatedEmail())
            ->to(Address::create('email@address.com'))
            ->subject('subject')
            ->htmlTemplate('@CwaApi/emails/user_enabled.html.twig')
            ->context(
                [
                    'website_name' => 'my website',
                    'user' => $user,
                    'login_url' => 'https://login',
                ]
            );

        $this->assertEmailEquals($email, $factory->create($user, ['website_name' => 'my website']), UserEnabledEmailFactory::MESSAGE_ID_PREFIX);
    }
}
