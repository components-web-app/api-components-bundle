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

use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeAllFailedException;
use Silverback\ApiComponentsBundle\Exception\HttpCachePurgeFailedException;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurgeAll;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurger;
use Silverback\ApiComponentsBundle\Utility\CacheTag;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'silverback:api-components:purge-http-cache', description: 'Purges one page with --path or given tags with --tag; with --all, purges every cached response, API and rendered HTML together, so every page is rendered cold: a last resort')]
final class PurgeHttpCacheCommand extends Command
{
    public function __construct(
        private readonly HttpCachePurgeAll $httpCachePurgeAll,
        private readonly ?HttpCachePurger $httpCachePurger = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('all', null, InputOption::VALUE_NONE, 'Purge every cached response, API and rendered HTML together')
            ->addOption('tag', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Purge only this cache tag (repeatable)')
            ->addOption('path', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Purge only the cache tag a write to the route at this path purges, e.g. /about-us (repeatable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tags = $input->getOption('tag');
        $paths = $input->getOption('path');

        $all = true === $input->getOption('all');

        if ($all === ([] !== $tags || [] !== $paths)) {
            $output->writeln('<error>Pass --all to purge everything, or --tag and/or --path to purge only those, never both</error>');

            return Command::INVALID;
        }

        if ($all) {
            return $this->purgeAll($output);
        }

        return $this->purgeTags($tags, $paths, $output);
    }

    /**
     * @param list<string> $tags
     * @param list<string> $paths
     */
    private function purgeTags(array $tags, array $paths, OutputInterface $output): int
    {
        foreach ($paths as $path) {
            if (!str_starts_with($path, '/')) {
                $output->writeln(\sprintf('<error>A path must start with "/": "%s"</error>', $path));

                return Command::INVALID;
            }
        }

        if (null === $this->httpCachePurger || !$this->httpCachePurger->canPurgeTags()) {
            $output->writeln('No HTTP cache purger is configured, so nothing was purged');

            return Command::SUCCESS;
        }

        foreach ($paths as $path) {
            $tags[] = $this->httpCachePurger->getRouteTag($path);
        }
        $tags = array_values(array_unique($tags));

        foreach ($tags as $tag) {
            if (CacheTag::EMPTY_MESSAGE === CacheTag::violation($tag)) {
                $output->writeln('<error>A cache tag cannot be empty</error>');

                return Command::INVALID;
            }
            if (null !== CacheTag::violation($tag)) {
                $output->writeln(\sprintf('<error>A cache tag cannot contain a space or a comma: "%s"</error>', $tag));

                return Command::INVALID;
            }
        }

        try {
            $this->httpCachePurger->purgeTags($tags);
        } catch (HttpCachePurgeFailedException $exception) {
            $output->writeln(\sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln('Purged the HTTP cache tags:');
        foreach ($tags as $tag) {
            $output->writeln(\sprintf('  %s', $tag));
        }

        return Command::SUCCESS;
    }

    private function purgeAll(OutputInterface $output): int
    {
        if (!$this->httpCachePurgeAll->canPurgeAll()) {
            $output->writeln('The configured HTTP cache purger cannot purge the whole cache, so nothing was purged');

            return Command::SUCCESS;
        }

        try {
            $this->httpCachePurgeAll->purgeAll();
        } catch (HttpCachePurgeAllFailedException $exception) {
            $output->writeln(\sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln('Purged the whole HTTP cache');

        return Command::SUCCESS;
    }
}
