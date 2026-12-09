<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Privacy;

use Silverback\ApiComponentsBundle\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class PersonalDataExportAction
{
    public const string SELF_ROUTE = 'api_components_personal_data_export';
    public const string SELF_PATH = '/me/export';
    public const string USER_ROUTE = 'api_components_user_personal_data_export';
    public const string USER_PATH = '/users/{id}/export';

    public function __construct(
        private TwoFactorRequests $requests,
        private AuthorizationCheckerInterface $authorizationChecker,
        private PersonalDataExport $export,
        private AuditLog $auditLog,
        private StepUp $stepUp,
    ) {
    }

    public function self(Request $request): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorResponses::unauthorized('Sign in to export your data.');
        }

        return $this->refusal($user, $request) ?? $this->respond($user, true);
    }

    public function user(string $id, Request $request): Response
    {
        $caller = $this->requests->signedInUser();
        if (null === $caller) {
            return TwoFactorResponses::unauthorized('Sign in to export a user\'s data.');
        }
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            return TwoFactorResponses::forbidden('user_admin_required', 'Only a user admin can export a user\'s data.');
        }
        $user = $this->requests->find($id, false);
        if (null === $user) {
            return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!$this->authorizationChecker->isGranted(UserManagementVoter::MANAGE_USER, $user)) {
            return TwoFactorResponses::forbidden('cannot_manage_user', 'You cannot manage this user.');
        }

        return $this->refusal($caller, $request) ?? $this->respond($user, (string) $user->getId() === (string) $caller->getId());
    }

    private function refusal(AbstractUser $caller, Request $request): ?Response
    {
        $body = TwoFactorRequests::json($request);
        if (!$this->requests->isPasswordValid($caller, $body['password'] ?? null)) {
            return TwoFactorRequests::passwordViolation($caller, $body['password'] ?? null);
        }

        return $this->stepUp->refuse($caller, $body[TwoFactorResponses::CODE_PROPERTY] ?? null);
    }

    private function respond(AbstractUser $user, bool $isSelf): Response
    {
        $response = new JsonResponse($this->export->export($user, $isSelf));
        $response->setEncodingOptions($response->getEncodingOptions() | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'personal-data-' . $user->getId() . '.json'));
        $this->auditLog->record(AuditLog::PERSONAL_DATA_EXPORTED, $user);

        return TwoFactorResponses::private($response);
    }
}
