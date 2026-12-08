<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Doctrine\Extension\ORM;

use Doctrine\DBAL\Tools\DsnParser;

trait RouteDatabaseTrait
{
    /**
     * @return array<string, mixed>
     */
    private static function connectionParameters(): array
    {
        $url = getenv('ROUTE_EXTENSION_DATABASE_URL');
        if (false === $url || '' === $url) {
            return ['driver' => 'pdo_sqlite', 'memory' => true];
        }
        $parameters = (new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'mariadb' => 'pdo_mysql']))->parse($url);
        if ('pdo_mysql' === $parameters['driver']) {
            $parameters['charset'] = 'utf8mb4';
            $parameters['defaultTableOptions'] = ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        }

        return $parameters;
    }
}
