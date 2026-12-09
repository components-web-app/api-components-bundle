<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Symfony\Component\HttpFoundation\Response;

final readonly class ToolResponse
{
    /**
     * @param list<string> $notes
     */
    public function __construct(
        public Response $response,
        public array $notes = [],
    ) {
    }

    public function withNote(string $note): self
    {
        return new self($this->response, [...$this->notes, $note]);
    }
}
