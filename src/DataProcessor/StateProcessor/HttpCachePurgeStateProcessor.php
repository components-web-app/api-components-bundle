<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProcessor\StateProcessor;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Silverback\ApiComponentsBundle\ApiResource\HttpCachePurge;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurgeAll;
use Silverback\ApiComponentsBundle\HttpCache\HttpCachePurger;
use Silverback\ApiComponentsBundle\Utility\CacheTag;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * @implements ProcessorInterface<HttpCachePurge, null>
 */
final class HttpCachePurgeStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly HttpCachePurgeAll $httpCachePurgeAll,
        private readonly ?HttpCachePurger $httpCachePurger = null,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        if (true === $data->all) {
            if (!$this->httpCachePurgeAll->canPurgeAll()) {
                throw new HttpException(501, 'The configured HTTP cache purger cannot purge the whole cache.');
            }
            $this->httpCachePurgeAll->purgeAll();

            return null;
        }

        if (null === $this->httpCachePurger || !$this->httpCachePurger->canPurgeTags()) {
            throw new HttpException(501, 'No HTTP cache purger is configured, so nothing can be purged.');
        }

        $tags = $data->tags ?? [];
        $violations = new ConstraintViolationList();
        foreach ($data->paths ?? [] as $index => $path) {
            $tag = $this->httpCachePurger->getRouteTag($path);
            $message = CacheTag::violation($tag);
            if (null !== $message) {
                $violations->add(new ConstraintViolation($message, $message, [], $data, \sprintf('paths[%d]', $index), $path));
                continue;
            }
            $tags[] = $tag;
        }

        if (\count($violations) > 0) {
            throw new ValidationException($violations);
        }

        $this->httpCachePurger->purgeTags(array_values(array_unique($tags)));

        return null;
    }
}
