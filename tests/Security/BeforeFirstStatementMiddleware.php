<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;

final class BeforeFirstStatementMiddleware implements Middleware
{
    public function __construct(private readonly string $keyword, private ?\Closure $callback)
    {
    }

    public function runBefore(string $sql): void
    {
        $callback = $this->callback;
        if (null === $callback || !str_starts_with(strtoupper(ltrim($sql)), $this->keyword)) {
            return;
        }
        $this->callback = null;
        $callback();
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly BeforeFirstStatementMiddleware $middleware)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): Connection
            {
                return new class(parent::connect($params), $this->middleware) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly BeforeFirstStatementMiddleware $middleware)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $this->middleware->runBefore($sql);

                        return parent::prepare($sql);
                    }
                };
            }
        };
    }
}
