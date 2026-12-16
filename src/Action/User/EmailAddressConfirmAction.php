<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\User;

use Cwa\ApiBundle\Exception\InvalidArgumentException;
use Cwa\ApiBundle\Exception\UnexpectedValueException;
use Cwa\ApiBundle\Helper\User\EmailAddressManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class EmailAddressConfirmAction
{
    private EmailAddressManager $emailAddressManager;

    public function __construct(EmailAddressManager $emailAddressManager)
    {
        $this->emailAddressManager = $emailAddressManager;
    }

    public function __invoke(string $username, string $emailAddress, string $token): Response
    {
        try {
            $this->emailAddressManager->confirmNewEmailAddress($username, $emailAddress, $token);
        } catch (InvalidArgumentException $exception) {
            return new Response(null, Response::HTTP_NOT_FOUND);
        } catch (UnexpectedValueException $exception) {
            return new Response(null, Response::HTTP_UNAUTHORIZED);
        }

        $response = new Response(null, Response::HTTP_OK);
        $response->setCache([
            'private' => true,
            's_maxage' => 0,
            'max_age' => 0,
        ]);

        return $response;
    }
}
