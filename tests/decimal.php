<?php

declare(strict_types = 1);

use BcMathDecimal\Decimal;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require_once is_file($autoload) ? $autoload : dirname(__DIR__) . '/src/Decimal.php';

/**
 * Verify a decimal result or scalar with strict equality.
 *
 * @param mixed $expected Expected scalar.
 * @param mixed $actual Actual decimal or scalar.
 * @param string $label Scenario under test.
 *
 * @return void
 */
function verify(mixed $expected, mixed $actual, string $label): void
{
    $value = $actual instanceof Decimal ? $actual->toString() : $actual;

    if($expected !== $value) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($value, true));
    }
}

/**
 * Verify that an invalid operation throws the required exception.
 *
 * @param class-string<Throwable> $exception Expected exception type.
 * @param callable(): mixed $operation Operation to run.
 *
 * @return void
 */
function verifyThrows(string $exception, callable $operation): void
{
    try {
        $operation();
    }
    catch(Throwable $error) {
        if($error instanceof $exception) {
            return;
        }

        throw $error;
    }

    throw new RuntimeException('Expected ' . $exception);
}

$originalScale = bcscale(2);

$price = new Decimal('1234.50');
verify('1,543.13', $price->mul('1.25')->toFixed(2, true), 'Chained money calculation with a halfway tie');
verify('1234.50', $price, 'Arithmetic preserves the original operand');
verify('0.30', (new Decimal('0.10'))->add('0.20'), 'Exact addition retains fractional zeroes');
verify('9007199254740993.01', (new Decimal('9007199254740993.11'))->sub('0.10'), 'Exact subtraction beyond float precision');
verify('0.14285714', (new Decimal(1, 2))->div(new Decimal(7, 8)), 'Division uses higher operand precision');
verify('0.00000000000000000000033333', (new Decimal('1e-21', 5))->div(3), 'Division of a very small value');
verify('1.3', (new Decimal(1, 2))->div(new Decimal('0.8', 2)), 'Division rounds an exact tie away from zero');
verify('-1.3', (new Decimal(-1, 2))->div('0.8'), 'Negative quotient ties also round away from zero');
verify('1.24', (new Decimal(122, 3))->div(98), 'An inexact quotient just below a tie rounds down');
verify('1.25', (new Decimal(127, 3))->div(102), 'An inexact quotient just above a tie rounds up');
verify('1.3', (new Decimal('10', 2))->div(new Decimal('7.99999', 6))->round(1, Decimal::ROUND_HALF_UP), 'Round with specified mode');
verify('0.50', (new Decimal('1.00'))->div(2), 'Exact quotient keeps preferred scale');
verify('3', new Decimal('2.5', 1), 'Construction rounds significant digit ties away from zero');
verify('3', (new Decimal(2, 1))->add('0.5'), 'Addition rounds significant digit ties away from zero');
verify('10.0', new Decimal('9.995', 3), 'Precision adjusts after rounding carries');
verify('0.2235', (new Decimal('0.1', 4))->add('0.123456789'), 'Scalar operands inherit precision');
verify(40, (new Decimal(new Decimal('1', 40), 6))->precision(), 'Copy cannot reduce precision');
verify(6, (new Decimal(new Decimal('1', 6)))->precision(), 'Copy preserves precision when omitted');

verify(1, (new Decimal('100'))->compareTo(new Decimal('9')), 'Comparison uses numeric ordering');
verify(-1, (new Decimal('0.09'))->compareTo('0.1'), 'String comparison uses numeric ordering');
verify(1, (new Decimal('1.0001', 5))->compareTo('1.00001'), 'Scalar comparison keeps the full operand value');
verify(-1, (new Decimal('1.00', 3))->compareTo(new Decimal('1.0', 4)), 'Precision breaks numeric ties');
verify(true, (new Decimal('1.00'))->equals(new Decimal('1')), 'Scale does not break numeric ties');
verify('0', (new Decimal('-0.00'))->toFixed(), 'Zero rounds without a negative sign');

verify('-1', (new Decimal('-5.7'))->mod('2.1'), 'Modulo truncates both values');
verify('-1.5', (new Decimal('-5.7'))->rem('2.1'), 'Remainder preserves fractional values');
verify('0.125', (new Decimal(2))->pow(-3), 'Negative integer exponent');
verify('1.23', (new Decimal('1.07', 3))->pow(3), 'Power rounds only the final result');
verify('0.030', (new Decimal('0.000900'))->sqrt(), 'Exact square root keeps preferred scale');
verify('0.31623', (new Decimal('0.1', 5))->sqrt(), 'Square root handles a negative odd decimal exponent');
verify('0.031623', (new Decimal('0.001', 5))->sqrt(), 'Square root keeps significant digits on small values');
verify('0.001230', (new Decimal('123.0'))->shift(-5), 'Shift preserves fractional zeroes');
verify('3.75', Decimal::sum(['1.25', '2.50']), 'Sum preserves the result scale');
verify('1.875', Decimal::avg((static function(): Generator {
    yield '1.25';
    yield '2.50';
})()), 'Average accepts a generator');

$half = new Decimal('2.5');
verify('3', $half->round(), 'Default rounding sends a positive tie away from zero');
verify('-3', $half->negate()->round(), 'Default rounding sends a negative tie away from zero');
verify('2', $half->round(0, Decimal::ROUND_HALF_EVEN), 'Half-even remains available explicitly');

$negative = new Decimal('-2.55');
verify('-2.5', $negative->round(1, Decimal::ROUND_HALF_ODD), 'Half-odd rounding');
verify('-2.6', $negative->round(1, Decimal::ROUND_FLOOR), 'Directed rounding');
verify('-2.5', $negative->round(1, RoundingMode::PositiveInfinity), 'Native rounding mode');
verify('-3', $negative->floor(), 'Floor of a negative value');
verify('-2', $negative->ceil(), 'Ceiling of a negative value');
verify('2.55', $negative->abs(), 'Absolute value');
verify('2.55', $negative->negate(), 'Negation');
verify('-12.3', (new Decimal('-12.300'))->trim(), 'Trim fractional zeroes');
verify('-1,234,567.00', (new Decimal('-1234567'))->toFixed(2, true), 'Group all thousands without a float');
verify('1250', (new Decimal('1249.9'))->toFixed(-1), 'Negative places round to tens');

verify(PHP_INT_MIN, (new Decimal((string) PHP_INT_MIN . '.5'))->toInt(), 'Integer conversion truncates before checking range');
verify(0.125, (new Decimal('0.125'))->toFloat(), 'Float conversion is explicit');
verify('"1234.50"', json_encode($price, JSON_THROW_ON_ERROR), 'JSON preserves decimals as strings');
verify(true, $price->equals(unserialize(serialize($price))), 'Serialization preserves value and precision');
verify(true, (new Decimal('-7.00'))->isOdd(), 'Negative odd integer');
verify(false, (new Decimal('7.50'))->isOdd(), 'Fraction is not an odd integer');

verifyThrows(TypeError::class, static fn() => new Decimal(0.1));
verifyThrows(InvalidArgumentException::class, static fn() => new Decimal('NaN'));
verifyThrows(InvalidArgumentException::class, static fn() => new Decimal('1x'));
verifyThrows(InvalidArgumentException::class, static fn() => new Decimal('1', 0));
verifyThrows(InvalidArgumentException::class, static fn() => $price->round(1, 999));
verifyThrows(DivisionByZeroError::class, static fn() => $price->div('0.00'));
verifyThrows(DivisionByZeroError::class, static fn() => $price->mod('0.99'));
verifyThrows(DivisionByZeroError::class, static fn() => Decimal::avg([]));
verifyThrows(DomainException::class, static fn() => $price->pow('0.5'));
verifyThrows(DomainException::class, static fn() => $negative->sqrt());
verifyThrows(OverflowException::class, static fn() => (new Decimal('1e100'))->toInt());
verifyThrows(OverflowException::class, static fn() => (new Decimal('1e400'))->toFloat());
verifyThrows(UnderflowException::class, static fn() => (new Decimal('1e-400'))->toFloat());

bcscale($originalScale);

echo 'Decimal compatibility tests passed.' . PHP_EOL;