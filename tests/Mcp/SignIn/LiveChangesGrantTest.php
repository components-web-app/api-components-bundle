<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp\SignIn;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantConnection;
use Silverback\ApiComponentsBundle\Mcp\SignIn\LiveChangesGrant;
use Silverback\ApiComponentsBundle\Security\PasswordAttemptLimiter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

#[CoversClass(LiveChangesGrant::class)]
final class LiveChangesGrantTest extends SignInTestCase
{
    public static function bodies(): iterable
    {
        yield 'nothing asked' => [[], true, true, null];
        yield 'turned off' => [['liveChanges' => false], true, true, null];
        yield 'turned off on a site with the switch off' => [['liveChanges' => false], false, false, null];
        yield 'not a boolean' => [['liveChanges' => 'yes', 'password' => 'password'], true, true, ['liveChanges', 'Send liveChanges as a boolean.']];
        yield 'the site switch off' => [['liveChanges' => true, 'password' => 'password'], false, true, ['liveChanges', 'Live changes by assistants are switched off for this site.']];
        yield 'no password' => [['liveChanges' => true], true, true, ['password', 'Enter your current password to let this assistant make live changes.']];
        yield 'an empty password' => [['liveChanges' => true, 'password' => ''], true, true, ['password', 'Enter your current password to let this assistant make live changes.']];
        yield 'a password that is not a string' => [['liveChanges' => true, 'password' => 1], true, true, ['password', 'Enter your current password to let this assistant make live changes.']];
        yield 'a wrong password' => [['liveChanges' => true, 'password' => 'wrong'], true, true, ['password', 'The password is not correct.']];
        yield 'the password' => [['liveChanges' => true, 'password' => 'password'], true, true, null];
    }

    /**
     * @param array<string, mixed>       $body
     * @param array{string, string}|null $violation
     */
    #[DataProvider('bodies')]
    public function test_turning_it_on_needs_the_site_switch_and_the_password(array $body, bool $isEnabled, bool $isGranted, ?array $violation): void
    {
        $refusal = $this->liveChangesGrant($isEnabled, $isGranted)->refuse($this->user, $body);

        self::assertSame(null === $violation ? null : ['title' => 'An error occurred', 'status' => 422, 'detail' => $violation[0] . ': ' . $violation[1], 'violations' => [['propertyPath' => $violation[0], 'message' => $violation[1]]]], null === $refusal ? null : self::json($refusal));
        self::assertSame(null === $violation ? null : 'application/problem+json', $refusal?->headers->get('Content-Type'));
    }

    public function test_an_admin_who_cannot_publish_is_refused_before_the_password_is_checked(): void
    {
        $response = $this->liveChangesGrant(true, false)->refuse($this->user, ['liveChanges' => true, 'password' => 'wrong']);

        self::assertSame([403, 'application/problem+json', ['title' => 'An error occurred', 'status' => 403, 'detail' => 'Only an admin who can publish can let an assistant make live changes.', 'reason' => 'cannot_publish']], [$response?->getStatusCode(), $response?->headers->get('Content-Type'), json_decode((string) $response?->getContent(), true)]);
    }

    public function test_an_admin_who_edits_drafts_but_cannot_publish_is_neither_offered_it_nor_may_turn_it_on(): void
    {
        $grant = $this->liveChangesGrant(true, false, true);

        self::assertFalse($grant->isOffered());
        self::assertSame(403, $grant->refuse($this->user, ['liveChanges' => true, 'password' => 'password'])?->getStatusCode());
        self::assertTrue($this->liveChangesGrant(true, true)->isOffered());
    }

    public function test_password_attempts_are_limited_per_user_to_five_in_fifteen_minutes(): void
    {
        self::assertSame([5, 900], [PasswordAttemptLimiter::LIMIT, PasswordAttemptLimiter::WINDOW_SECONDS]);
        $grant = $this->liveChangesGrant();
        $wrong = ['liveChanges' => true, 'password' => 'wrong'];
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            self::assertSame(422, $grant->refuse($this->user, $wrong)?->getStatusCode());
        }
        self::assertNull($grant->refuse($this->createUser('other'), ['liveChanges' => true, 'password' => 'password']));
        self::assertSame(422, $grant->refuse($this->user, ['liveChanges' => true])?->getStatusCode());

        $this->expectException(TooManyRequestsHttpException::class);
        $grant->refuse($this->user, ['liveChanges' => true, 'password' => 'password']);
    }

    public function test_turning_it_on_with_the_right_password_uses_no_attempt(): void
    {
        $grant = $this->liveChangesGrant();
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            self::assertNull($grant->refuse($this->user, ['liveChanges' => true, 'password' => 'password']));
        }

        self::assertSame(422, $grant->refuse($this->user, ['liveChanges' => true, 'password' => 'wrong'])?->getStatusCode());
    }

    public function test_an_sso_only_admin_turns_it_on_with_a_recent_sign_in_at_their_provider_instead_of_a_password(): void
    {
        $this->user->setSsoOnly(true);
        $this->entityManager->flush();
        $grant = $this->liveChangesGrant();

        $refused = $grant->refuse($this->user, ['liveChanges' => true, 'password' => 'password']);
        $this->requestStack->push(new Request([], [], [], [SsoProof::COOKIE => $this->ssoProof()->issue($this->user, 'google')->getValue()]));

        self::assertSame([403, SsoProof::REAUTHENTICATION_REQUIRED], [$refused?->getStatusCode(), null === $refused ? null : self::json($refused)['reason']]);
        self::assertNull($grant->refuse($this->user, ['liveChanges' => true]));
    }

    public function test_it_is_offered_and_on_only_with_the_site_switch_and_the_permission(): void
    {
        $connection = new AssistantConnection($this->user, 'Claude', 'claude.ai', 'claude.ai', 'https://claude.ai/api/mcp/auth_callback', self::ENDPOINT, new \DateTimeImmutable());
        $connection->liveChanges = true;

        self::assertSame([true, true, ['content:read', 'content:draft', 'content:live']], [$this->liveChangesGrant(true, true)->isOffered(), $this->liveChangesGrant(true, true)->isOn($connection), $this->liveChangesGrant(true, true)->permissions($connection)]);
        self::assertSame([false, false, ['content:read', 'content:draft']], [$this->liveChangesGrant(false, true)->isOffered(), $this->liveChangesGrant(false, true)->isOn($connection), $this->liveChangesGrant(false, true)->permissions($connection)]);
        self::assertFalse($this->liveChangesGrant(true, false)->isOffered());
        $connection->liveChanges = false;
        self::assertSame([false, ['content:read', 'content:draft']], [$this->liveChangesGrant(true, true)->isOn($connection), $this->liveChangesGrant(true, true)->permissions($connection)]);
    }
}
