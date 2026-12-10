<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mercure;

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node\BinaryNode;
use Symfony\Component\ExpressionLanguage\Node\NameNode;
use Symfony\Component\ExpressionLanguage\Node\Node;
use Symfony\Component\ExpressionLanguage\Node\UnaryNode;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class SecurityWithoutObject
{
    private const array OBJECT_VARIABLES = ['object', 'subject', 'previous_object'];
    private const array AND_OPERATORS = ['and', '&&'];
    private const array OR_OPERATORS = ['or', '||'];
    private const array NOT_OPERATORS = ['not', '!'];

    private readonly ExpressionLanguage $expressionLanguage;

    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
        $this->expressionLanguage = new ExpressionLanguage();
    }

    public function decide(string $security): ?bool
    {
        try {
            $node = $this->expressionLanguage->parse($security, [], Parser::IGNORE_UNKNOWN_VARIABLES | Parser::IGNORE_UNKNOWN_FUNCTIONS)->getNodes();

            return $this->namesTheObject($node) ? $this->decideNode($node) : $this->authorizationChecker->isGranted(new Expression($security));
        } catch (\Throwable) {
            return false;
        }
    }

    private function decideNode(Node $node): ?bool
    {
        $operator = $node->attributes['operator'] ?? null;

        if ($node instanceof UnaryNode && \in_array($operator, self::NOT_OPERATORS, true)) {
            $decision = $this->decideNode($node->nodes['node']);

            return null === $decision ? null : !$decision;
        }

        if ($node instanceof BinaryNode && \in_array($operator, self::AND_OPERATORS, true)) {
            return $this->decideBoth($node, false);
        }

        if ($node instanceof BinaryNode && \in_array($operator, self::OR_OPERATORS, true)) {
            return $this->decideBoth($node, true);
        }

        if ($this->namesTheObject($node)) {
            return null;
        }

        return $this->authorizationChecker->isGranted(new Expression($node->dump()));
    }

    private function decideBoth(BinaryNode $node, bool $settles): ?bool
    {
        $left = $this->decideNode($node->nodes['left']);
        if ($settles === $left) {
            return $settles;
        }

        $right = $this->decideNode($node->nodes['right']);
        if ($settles === $right) {
            return $settles;
        }

        return null === $left || null === $right ? null : !$settles;
    }

    private function namesTheObject(Node $node): bool
    {
        if ($node instanceof NameNode && \in_array($node->attributes['name'], self::OBJECT_VARIABLES, true)) {
            return true;
        }

        foreach ($node->nodes as $child) {
            if ($this->namesTheObject($child)) {
                return true;
            }
        }

        return false;
    }
}
