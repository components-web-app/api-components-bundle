<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Command;

use Doctrine\ORM\NonUniqueResultException;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorReset;
use Silverback\ApiComponentsBundle\Repository\User\UserRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class UserResetTwoFactorCommand extends Command
{
    public const string NAME = 'silverback:api-components:user:reset-two-factor';

    public function __construct(private readonly UserRepositoryInterface $users, private readonly TwoFactorReset $reset)
    {
        parent::__construct(self::NAME);
        $this->setDescription('Turns two-factor sign-in off for a user who has lost every second factor, signs them out everywhere and emails them.');
        $this->addArgument('username', InputArgument::REQUIRED, 'The username of the user');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = (string) $input->getArgument('username');
        try {
            $user = $this->users->loadUserByIdentifier($username);
        } catch (NonUniqueResultException) {
            $user = null;
        }
        if (null === $user || mb_strtolower(trim($user->getUsername())) !== mb_strtolower(trim($username))) {
            $output->writeln(\sprintf('<error>No user has the username "%s".</error>', $username));

            return self::FAILURE;
        }
        $this->reset->reset($user, 'the console');
        $output->writeln(\sprintf('Two-factor sign-in was reset for "%s".', $user->getUsername()));

        return self::SUCCESS;
    }
}
