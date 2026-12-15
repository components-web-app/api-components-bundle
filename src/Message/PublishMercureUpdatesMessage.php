<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Message;

final readonly class PublishMercureUpdatesMessage
{
    public const string CREATE = 'create';
    public const string UPDATE = 'update';
    public const string DELETE = 'delete';

    /**
     * @param class-string                                                                                                                               $resourceClass
     * @param array<string, mixed>                                                                                                                       $identifier
     * @param string|list<string>                                                                                                                        $topics
     * @param array{private?: bool, id?: string|null, type?: string|null, retry?: int|null, data?: string, normalization_context?: array<string, mixed>} $options
     * @param array<string, mixed>                                                                                                                       $server
     * @param array{class: class-string, id: string}|null                                                                                                $writer
     * @param array{clientId: string, userId: string, at: string}|null                                                                                   $lastWrite
     */
    public function __construct(
        public string $type,
        public string $resourceClass,
        public array $identifier,
        public string $iri,
        public string $absoluteIri,
        public string|array $topics,
        public array $options = [],
        public ?string $hub = null,
        public bool $draft = false,
        public bool $leftPublic = false,
        public array $server = [],
        public ?array $writer = null,
        public ?array $lastWrite = null,
    ) {
    }
}
