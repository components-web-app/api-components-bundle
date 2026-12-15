<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\User;

use Silverback\ApiComponentsBundle\Validator\Constraints\PasswordPolicy;
use Symfony\Component\HttpFoundation\JsonResponse;

final readonly class PasswordPolicyAction
{
    public const string ROUTE = 'api_components_password_policy';
    public const string PATH = '/_/password_policy';
    public const int MAX_AGE = 300;

    public function __construct(private int $minLength, private bool $notCompromised)
    {
    }

    public function __invoke(): JsonResponse
    {
        $response = new JsonResponse(['minLength' => $this->minLength, 'maxLength' => PasswordPolicy::MAX_LENGTH, 'notCompromised' => $this->notCompromised]);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->setSharedMaxAge(self::MAX_AGE);

        return $response;
    }
}
