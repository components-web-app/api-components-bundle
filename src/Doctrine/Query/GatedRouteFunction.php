<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Doctrine\Query;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\InputParameter;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class GatedRouteFunction extends FunctionNode
{
    public const string NAME = 'CWA_GATED_ROUTE';

    private Node|string $routeId;
    private InputParameter $now;

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->routeId = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_COMMA);
        $this->now = $parser->InputParameter();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker): string
    {
        $routeId = $sqlWalker->walkArithmeticPrimary($this->routeId);
        $sql = RouteRepository::gatedRouteIdsSql($sqlWalker->getEntityManager(), '__cwa_now__');
        $parts = explode('__cwa_now__', $sql);
        $rendered = array_shift($parts);
        foreach ($parts as $part) {
            $rendered .= $sqlWalker->walkInputParameter($this->now) . $part;
        }

        return \sprintf('(CASE WHEN %s IN (%s) THEN 1 ELSE 0 END)', $routeId, $rendered);
    }
}
