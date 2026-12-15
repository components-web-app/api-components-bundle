<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class FieldAccess
{
    public function __construct(
        private RecordedFields $recordedFields,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string>
     */
    public function denied(string $class, array $fields): array
    {
        if (!class_exists($class)) {
            return $fields;
        }
        $secured = $this->recordedFields->of($class)['secured'];
        $denied = [];
        foreach ($fields as $field) {
            foreach ($secured[$field] ?? [] as $expression) {
                if (!$this->isGranted($expression)) {
                    $denied[] = $field;
                    break;
                }
            }
        }

        return $denied;
    }

    private function isGranted(string $expression): bool
    {
        if (1 === preg_match('/\b(?:object|subject|previous_object)\b/', $expression)) {
            return false;
        }

        try {
            return $this->authorizationChecker->isGranted(new Expression($expression));
        } catch (\Throwable) {
            return false;
        }
    }
}
