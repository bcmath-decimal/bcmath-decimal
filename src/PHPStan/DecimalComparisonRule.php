<?php

declare(strict_types = 1);

namespace BcMathDecimal\PHPStan;

use BcMathDecimal\Decimal;
use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;

/**
 * @implements Rule<BinaryOp>
 */
final class DecimalComparisonRule implements Rule
{
    /**
     * Subscribe to binary expressions.
     *
     * @return class-string<BinaryOp> The node type checked by this rule.
     */
    public function getNodeType(): string
    {
        return BinaryOp::class;
    }

    /**
     * Report a comparison operator applied to a known Decimal operand.
     *
     * @param BinaryOp $node Binary expression under analysis.
     * @param Scope $scope Types known at this point in the code.
     *
     * @return list<IdentifierRuleError> A diagnostic for an unsafe comparison, or an empty list.
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $operator = $node->getOperatorSigil();
        $method   = match($operator) {
            '==', '!=', '<>' => 'equals()',
            '<', '>', '<=', '>=', '<=>' => 'compareTo()',
            default => null,
        };

        if($method === null) {
            return [];
        }

        if(!$this->hasDecimalType($scope->getType($node->left)) && !$this->hasDecimalType($scope->getType($node->right))) {
            return [];
        }

        return [
            RuleErrorBuilder::message(sprintf('Use Decimal::%s instead of "%s" for numeric comparisons involving a Decimal.', $method, $operator))
                ->identifier('bcmathDecimal.comparisonOperator')
                ->build(),
        ];
    }

    /**
     * Check for a Decimal type, including as a member of a union.
     *
     * @param Type $type Inferred type of the operand.
     *
     * @return bool Whether the inferred type includes the package Decimal class.
     */
    private function hasDecimalType(Type $type): bool
    {
        if($type instanceof UnionType) {
            return array_any($type->getTypes(), $this->hasDecimalType(...));
        }

        return array_any($type->getObjectClassNames(), static fn(string $class): bool => strcasecmp($class, Decimal::class) === 0);
    }
}