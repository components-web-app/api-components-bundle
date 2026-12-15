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

use Silverback\ApiComponentsBundle\Factory\User\UserFactory;
use Silverback\ApiComponentsBundle\Validator\Constraints\PasswordPolicy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Based on FOSUserBundle: https://github.com/FriendsOfSymfony/FOSUserBundle/blob/master/Command/CreateUserCommand.php.
 */
#[AsCommand(name: 'silverback:api-components:user:create')]
final class UserCreateCommand extends Command
{
    private UserFactory $userFactory;
    private array $questions = [];

    public function __construct(UserFactory $userFactory, private readonly ?ValidatorInterface $validator = null)
    {
        parent::__construct();
        $this->userFactory = $userFactory;
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Create a user.')
            ->setDefinition(
                [
                    new InputArgument('username', InputArgument::REQUIRED, 'The username'),
                    new InputArgument('email', InputArgument::REQUIRED, 'The email'),
                    new InputArgument('password', InputArgument::REQUIRED, 'The password'),
                    new InputOption('admin', null, InputOption::VALUE_NONE, 'Set the user as admin'),
                    new InputOption('super-admin', null, InputOption::VALUE_NONE, 'Set the user as super admin'),
                    new InputOption('cms-admin', null, InputOption::VALUE_NONE, 'Set the user as a CMS admin, who can edit content but not manage users'),
                    new InputOption('user-admin', null, InputOption::VALUE_NONE, 'Set the user as a user admin, who can manage users'),
                    new InputOption('inactive', null, InputOption::VALUE_NONE, 'Set the user as inactive'),
                    new InputOption('overwrite', null, InputOption::VALUE_NONE, 'Overwrite the user if they already exist'),
                ]
            )
            ->setHelp(
                <<<EOT
                    The <info>%command.name%</info> command creates a user:
                      <info>php %command.full_name% daniel</info>
                    This interactive shell will ask you for an email and then a password.
                    You can alternatively specify the email and password as the second and third arguments:
                      <info>php %command.full_name% daniel daniel@example.com mypassword</info>
                    You can create an admin via the admin flag:
                      <info>php %command.full_name% admin --admin</info>
                    You can create a super admin via the super-admin flag:
                      <info>php %command.full_name% admin --super-admin</info>
                    You can create a user who only edits content, only manages users, or both:
                      <info>php %command.full_name% editor --cms-admin --user-admin</info>
                    You can create an inactive user (will not be able to log in):
                      <info>php %command.full_name% disabled_user --inactive</info>
                    You can overwrite a user if they already exist:
                      <info>php %command.full_name% existing_username --overwrite</info>
                    EOT
            );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $username = (string) $input->getArgument('username');
        $email = (string) $input->getArgument('email');
        $password = (string) $input->getArgument('password');
        $inactive = $input->getOption('inactive');
        $superAdmin = $input->getOption('super-admin');
        $admin = $input->getOption('admin');
        $overwrite = $input->getOption('overwrite');

        try {
            $this->userFactory->create($username, $password, $email, $inactive, $superAdmin, $admin, $overwrite, $input->getOption('cms-admin'), $input->getOption('user-admin'));
        } catch (ValidationFailedException $exception) {
            $output->writeln(\sprintf('<error>Could not create user: %s</error>', $username));
            foreach ($exception->getViolations() as $violation) {
                $output->writeln(\sprintf('  %s: %s', $violation->getPropertyPath(), $violation->getMessage()));
            }

            return Command::FAILURE;
        }

        $output->writeln(\sprintf('Created user: <comment>%s</comment>', $username));
        foreach ($this->validator?->validate($password, new PasswordPolicy()) ?? [] as $violation) {
            $output->writeln(\sprintf('<comment>This password does not meet the password policy: %s</comment>', $violation->getMessage()));
        }

        return Command::SUCCESS;
    }

    /**
     * {@inheritdoc}
     */
    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        $this->checkUsernameQuestion($input);
        $this->checkEmailQuestion($input);
        $this->checkPasswordQuestion($input);

        if (!$this->questions) {
            return;
        }

        $questionHelper = $this->getHelper('question');
        if (!$questionHelper instanceof QuestionHelper) {
            throw new \LogicException(\sprintf('The "question" helper must be an instance of %s to ask for missing arguments, %s given.', QuestionHelper::class, get_debug_type($questionHelper)));
        }

        foreach ($this->questions as $name => $question) {
            $answer = $questionHelper->ask($input, $output, $question);
            $input->setArgument($name, $answer);
        }
    }

    private function checkUsernameQuestion(InputInterface $input): void
    {
        if (!$input->getArgument('username')) {
            $question = new Question('Please choose a username:');
            $question->setValidator(self::getNotEmptyValidator('Username'));
            $this->questions['username'] = $question;
        }
    }

    private function checkPasswordQuestion(InputInterface $input): void
    {
        if (!$input->getArgument('password')) {
            $question = new Question('Please choose a password:');
            $question
                ->setValidator(self::getNotEmptyValidator('Password'))
                ->setHidden(true);
            $this->questions['password'] = $question;
        }
    }

    private function checkEmailQuestion(InputInterface $input): void
    {
        if (!$input->getArgument('email')) {
            $question = new Question('Please choose an email (leave blank to use same as username):');
            $this->questions['email'] = $question;
        }
    }

    private static function getNotEmptyValidator(string $label): callable
    {
        return static function (?string $string) use ($label): string {
            if (null === $string || '' === $string) {
                throw new \Exception($label . ' can not be empty');
            }

            return $string;
        };
    }
}
