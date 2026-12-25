<?php

declare(strict_types = 1);

namespace BcMathDecimal;

use BcMath\Number;
use DivisionByZeroError;
use DomainException;
use InvalidArgumentException;
use JsonSerializable;
use OverflowException;
use RoundingMode;
use Stringable;
use TypeError;
use UnderflowException;

final class Decimal implements JsonSerializable, Stringable
{
    public const int DEFAULT_PRECISION = 28;
    public const int MIN_PRECISION = 1;
    public const int MAX_PRECISION = 10000;

    public const int ROUND_HALF_UP = PHP_ROUND_HALF_UP;
    public const int ROUND_HALF_DOWN = PHP_ROUND_HALF_DOWN;
    public const int ROUND_HALF_EVEN = PHP_ROUND_HALF_EVEN;
    public const int ROUND_HALF_ODD = PHP_ROUND_HALF_ODD;
    public const int ROUND_UP = 5;
    public const int ROUND_DOWN = 6;
    public const int ROUND_CEILING = 7;
    public const int ROUND_FLOOR = 8;
    public const int ROUND_TRUNCATE = self::ROUND_DOWN;
    public const int DEFAULT_ROUNDING = self::ROUND_HALF_UP;

    private const int MAX_PLACES = 100000;

    private Number $number;
    private int $precision;

    /**
     * Create a finite decimal from an integer, a numeric string, or another decimal.
     *
     * @param mixed $value Source value. Floats must be converted explicitly.
     * @param int|null $precision Minimum precision for a copy, or significant digits for a scalar.
     */
    public function __construct(mixed $value = 0, ?int $precision = null)
    {
        if(isset($this->number)) {
            throw new \LogicException('Cannot reinitialize an immutable decimal.');
        }

        $precision ??= $value instanceof self ? $value->precision : self::DEFAULT_PRECISION;

        if($precision < self::MIN_PRECISION || $precision > self::MAX_PRECISION) {
            throw new InvalidArgumentException('Decimal precision must be between 1 and ' . self::MAX_PRECISION . '.');
        }

        $this->precision = $value instanceof self ? max($precision, $value->precision) : $precision;
        $this->number    = $value instanceof self ? $value->number : self::limitPrecision(self::parse($value), $precision);
    }

    /**
     * Get the precision used for arithmetic.
     *
     * @return int The maximum number of significant digits.
     */
    public function precision(): int
    {
        return $this->precision;
    }

    /**
     * Add a value using the greater operand precision.
     *
     * @param mixed $value Integer, numeric string, or decimal.
     *
     * @return self The rounded sum.
     */
    public function add(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->arithmeticResult($this->number->add($other->number), $other->precision);
    }

    /**
     * Subtract a value using the greater operand precision.
     *
     * @param mixed $value Integer, numeric string, or decimal.
     *
     * @return self The rounded difference.
     */
    public function sub(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->arithmeticResult($this->number->sub($other->number), $other->precision);
    }

    /**
     * Multiply by a value using the greater operand precision.
     *
     * @param mixed $value Integer, numeric string, or decimal.
     *
     * @return self The rounded product.
     */
    public function mul(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->arithmeticResult($this->number->mul($other->number), $other->precision);
    }

    /**
     * Divide by a nonzero value using the greater operand precision.
     *
     * @param mixed $value Integer, numeric string, or decimal divisor.
     *
     * @return self The rounded quotient.
     */
    public function div(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->divide($this->number, $other->number, max($this->precision, $other->precision));
    }

    /**
     * Find the remainder after truncating both operands to integers.
     *
     * @param mixed $value Integer, numeric string, or decimal divisor.
     *
     * @return self The integer remainder.
     */
    public function mod(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->truncate()->rem($other->truncate());
    }

    /**
     * Find the remainder using the full decimal operands.
     *
     * @param mixed $value Integer, numeric string, or decimal divisor.
     *
     * @return self The rounded remainder, with the sign of the dividend.
     */
    public function rem(mixed $value): self
    {
        $other = $this->operand($value);

        return $this->arithmeticResult($this->number->mod($other->number), $other->precision);
    }

    /**
     * Raise the decimal to an integer power.
     *
     * @param mixed $exponent Integer, numeric string, or decimal with an integer value.
     *
     * @return self The rounded power.
     */
    public function pow(mixed $exponent): self
    {
        $other = $this->operand($exponent);

        if(!$other->isInteger()) {
            throw new DomainException('Decimal powers require an integer exponent.');
        }

        $power = $other->toInt();
        self::checkPlaces($power);

        $digits = strlen(str_replace('.', '', ltrim($this->number->value, '-')));

        if($digits * abs($power) > self::MAX_PLACES) {
            throw new OverflowException('Power exceeds the supported decimal size.');
        }

        $precision = max($this->precision, $other->precision);
        $number    = $this->number->pow(abs($power), $this->number->scale * abs($power));

        return $power < 0
            ? $this->divide(new Number(1), $number, $precision)
            : $this->arithmeticResult($number, $precision);
    }

    /**
     * Find the square root of a nonnegative decimal.
     *
     * @return self The rounded square root.
     */
    public function sqrt(): self
    {
        if($this->isNegative()) {
            throw new DomainException('Cannot find the square root of a negative decimal.');
        }

        $minimumScale = intdiv($this->number->scale, 2);

        if($this->isZero()) {
            return $this->withNumber((new Number(0))->round($minimumScale));
        }

        // An arithmetic right shift divides by two and rounds down for negative orders.
        $rootOrder = self::order($this->number) >> 1;
        $scale     = max($minimumScale, $this->precision - $rootOrder + 1);
        $root      = $this->number->sqrt($scale);

        if($root->mul($root)->compare($this->number) === 0) {
            return $this->arithmeticResult(self::trimScale($root, $minimumScale));
        }

        return $this->arithmeticResult($root);
    }

    /**
     * Shift the decimal point right for positive places and left for negative places.
     *
     * @param int $places Number of places to shift.
     *
     * @return self The shifted decimal.
     */
    public function shift(int $places): self
    {
        self::checkPlaces($places);

        return $this->withNumber(self::parse($this->number->value . 'e' . $places));
    }

    /**
     * Sum values in iteration order.
     *
     * @param iterable<int|string, self|string|int> $values Values to add.
     * @param int $precision Minimum precision used for the sum.
     *
     * @return self The rounded sum, or zero for an empty iterable.
     */
    public static function sum(iterable $values, int $precision = self::DEFAULT_PRECISION): self
    {
        $sum = new self(0, $precision);

        foreach($values as $value) {
            $sum = $sum->add($value);
        }

        return $sum;
    }

    /**
     * Average values in iteration order.
     *
     * @param iterable<int|string, self|string|int> $values Values to average.
     * @param int $precision Minimum precision used for the average.
     *
     * @return self The rounded average.
     */
    public static function avg(iterable $values, int $precision = self::DEFAULT_PRECISION): self
    {
        $sum   = new self(0, $precision);
        $count = 0;

        foreach($values as $value) {
            $sum = $sum->add($value);
            ++$count;
        }

        return $sum->divide($sum->number, new Number($count), $sum->precision);
    }

    /**
     * Compare decimal values, using precision to break ties between two decimals.
     *
     * @param mixed $other Value to compare against.
     *
     * @return int Negative one, zero, or one according to the comparison.
     */
    public function compareTo(mixed $other): int
    {
        if($other instanceof self) {
            $comparison = $this->number->compare($other->number);

            return $comparison === 0 ? $this->precision <=> $other->precision : $comparison;
        }

        if(is_bool($other)) {
            return true <=> $other;
        }

        if(is_float($other) && is_infinite($other)) {
            return $other > 0 ? -1 : 1;
        }

        try {
            $number = self::parse(is_float($other) ? (string) $other : $other);
        }
        catch(TypeError | InvalidArgumentException) {
            return 1;
        }

        return $this->number->compare($number);
    }

    /**
     * Check equality using the same rules as compareTo().
     *
     * @param mixed $other Value to compare against.
     *
     * @return bool Whether the values compare as equal.
     */
    public function equals(mixed $other): bool
    {
        return $this->compareTo($other) === 0;
    }

    /**
     * Get the numeric sign.
     *
     * @return int Negative one, zero, or one.
     */
    public function signum(): int
    {
        return $this->number->compare(0);
    }

    /**
     * Check whether the decimal is positive.
     *
     * @return bool Whether the value exceeds zero.
     */
    public function isPositive(): bool
    {
        return $this->signum() > 0;
    }

    /**
     * Check whether the decimal is negative.
     *
     * @return bool Whether the value is below zero.
     */
    public function isNegative(): bool
    {
        return $this->signum() < 0;
    }

    /**
     * Check whether the decimal is zero.
     *
     * @return bool Whether the value is numerically zero.
     */
    public function isZero(): bool
    {
        return $this->signum() === 0;
    }

    /**
     * Check whether the decimal has a whole number value.
     *
     * @return bool Whether the fractional part is zero.
     */
    public function isInteger(): bool
    {
        return $this->number->compare($this->truncate()->number) === 0;
    }

    /**
     * Check for NaN.
     *
     * @return bool Always false because construction requires a finite value.
     */
    public function isNaN(): bool
    {
        return false;
    }

    /**
     * Check for infinity.
     *
     * @return bool Always false because construction requires a finite value.
     */
    public function isInf(): bool
    {
        return false;
    }

    /**
     * Find the parity of the integer part.
     *
     * @return int Zero for an even integer part and one otherwise.
     */
    public function parity(): int
    {
        $integer = $this->truncate()->number->value;

        return ((int) substr($integer, -1)) % 2;
    }

    /**
     * Check whether the decimal is an even integer.
     *
     * @return bool Whether the decimal is a whole number divisible by two.
     */
    public function isEven(): bool
    {
        return $this->isInteger() && $this->parity() === 0;
    }

    /**
     * Check whether the decimal is an odd integer.
     *
     * @return bool Whether the decimal is a whole number with odd parity.
     */
    public function isOdd(): bool
    {
        return $this->isInteger() && $this->parity() === 1;
    }

    /**
     * Get the absolute value.
     *
     * @return self A nonnegative decimal of the same magnitude.
     */
    public function abs(): self
    {
        return $this->isNegative() ? $this->negate() : $this;
    }

    /**
     * Invert the sign.
     *
     * @return self The negated decimal.
     */
    public function negate(): self
    {
        return $this->withNumber((new Number(0))->sub($this->number));
    }

    /**
     * Round towards negative infinity.
     *
     * @return self The enclosing integer at or below the value.
     */
    public function floor(): self
    {
        return $this->withNumber($this->number->floor());
    }

    /**
     * Round towards positive infinity.
     *
     * @return self The enclosing integer at or above the value.
     */
    public function ceil(): self
    {
        return $this->withNumber($this->number->ceil());
    }

    /**
     * Discard the fractional part.
     *
     * @return self The integer part as a decimal.
     */
    public function truncate(): self
    {
        return $this->withNumber($this->number->round(0, RoundingMode::TowardsZero));
    }

    /**
     * Remove trailing fractional zeroes.
     *
     * @return self The same value with the shortest fixed-point representation.
     */
    public function trim(): self
    {
        return $this->withNumber(self::trimScale($this->number));
    }

    /**
     * Round to a number of decimal places.
     *
     * @param int $places Places after the decimal point, or negative for tens and above.
     * @param int|RoundingMode $mode Decimal rounding constant or PHP rounding mode.
     *
     * @return self The rounded decimal.
     */
    public function round(int $places = 0, int|RoundingMode $mode = self::DEFAULT_ROUNDING): self
    {
        self::checkPlaces($places);

        return $this->withNumber($this->number->round($places, self::roundingMode($mode)));
    }

    /**
     * Format with the requested number of decimal places.
     *
     * @param int $places Number of decimal places, or negative to round to tens and above.
     * @param bool $commas Whether to add thousands separators.
     * @param int|RoundingMode $mode Decimal rounding constant or PHP rounding mode.
     *
     * @return string The fixed-point representation.
     */
    public function toFixed(int $places = 0, bool $commas = false, int|RoundingMode $mode = self::DEFAULT_ROUNDING): string
    {
        $value = $this->round($places, $mode)->toString();

        if(!$commas) {
            return $value;
        }

        $parts    = explode('.', $value, 2);
        $sign     = str_starts_with($parts[0], '-') ? '-' : '';
        $digits   = strrev(ltrim($parts[0], '-'));
        $parts[0] = $sign . strrev(implode(',', str_split($digits, 3)));

        return implode('.', $parts);
    }

    /**
     * Convert the integer part to a native PHP integer.
     *
     * @return int The truncated value.
     */
    public function toInt(): int
    {
        $integer = $this->truncate()->number;

        if($integer->compare(PHP_INT_MIN) < 0 || $integer->compare(PHP_INT_MAX) > 0) {
            throw new OverflowException('Decimal does not fit in a PHP integer.');
        }

        return (int) $integer->value;
    }

    /**
     * Convert the decimal to a native PHP float.
     *
     * @return float The nearest representable floating-point value.
     */
    public function toFloat(): float
    {
        $value = (float) $this->number->value;

        if(is_infinite($value)) {
            throw new OverflowException('Decimal exceeds the PHP float range.');
        }

        if($value === 0.0 && !$this->isZero()) {
            throw new UnderflowException('Decimal underflows to zero as a PHP float.');
        }

        return $value;
    }

    /**
     * Format the decimal exactly in fixed-point notation.
     *
     * @return string The decimal string.
     */
    public function toString(): string
    {
        return $this->number->value;
    }

    /**
     * Format the decimal for a PHP string cast.
     *
     * @return string The decimal string.
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * Encode the decimal as a JSON string.
     *
     * @return string The exact decimal string.
     */
    public function jsonSerialize(): string
    {
        return $this->toString();
    }

    /**
     * Parse an integer or decimal string, expanding scientific notation for BCMath.
     *
     * @param mixed $value Integer or finite numeric string.
     *
     * @return Number The exact parsed value.
     */
    private static function parse(mixed $value): Number
    {
        if(is_int($value)) {
            return new Number($value);
        }

        if(!is_string($value)) {
            throw new TypeError('Decimal values must be integers, strings, or Decimal objects.');
        }

        if(!preg_match('/\A([+-]?)([0-9]*)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]+))?\z/', $value, $matches)) {
            throw new InvalidArgumentException('Expected a finite decimal string.');
        }

        $whole    = $matches[2];
        $fraction = $matches[3] ?? '';
        $exponent = (int) ($matches[4] ?? 0);
        $digits   = $whole . $fraction;

        if($digits === '') {
            throw new InvalidArgumentException('Expected a finite decimal string.');
        }

        self::checkPlaces($exponent);
        $point = strlen($whole) + $exponent;
        self::checkPlaces(max(strlen($digits), $point, strlen($digits) - $point));

        if($point <= 0) {
            $fixed = '0.' . str_repeat('0', -$point) . $digits;
        }
        elseif($point >= strlen($digits)) {
            $fixed = str_pad($digits, $point, '0');
        }
        else {
            $fixed = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }

        return new Number($matches[1] . $fixed);
    }

    /**
     * Use this decimal's precision for a scalar operand.
     *
     * @param mixed $value Integer, numeric string, or decimal.
     *
     * @return self The decimal operand.
     */
    private function operand(mixed $value): self
    {
        return $value instanceof self ? $value : new self($value, $this->precision);
    }

    /**
     * Wrap an already computed BCMath result without rounding it again.
     *
     * @param Number $number Computed value.
     * @param int|null $precision Optional result precision.
     *
     * @return self The immutable result.
     */
    private function withNumber(Number $number, ?int $precision = null): self
    {
        $result            = clone $this;
        $result->number    = $number;
        $result->precision = $precision ?? $this->precision;

        return $result;
    }

    /**
     * Apply significant-digit precision to an arithmetic result.
     *
     * @param Number $number Computed value.
     * @param int $otherPrecision Precision of the second operand, if any.
     *
     * @return self The rounded immutable result.
     */
    private function arithmeticResult(Number $number, int $otherPrecision = self::MIN_PRECISION): self
    {
        $precision = max($this->precision, $otherPrecision);

        return $this->withNumber(self::limitPrecision($number, $precision), $precision);
    }

    /**
     * Divide at a scale large enough to round the requested significant digits.
     *
     * @param Number $numerator Dividend.
     * @param Number $denominator Divisor.
     * @param int $precision Significant digits in the result.
     *
     * @return self The rounded quotient.
     */
    private function divide(Number $numerator, Number $denominator, int $precision): self
    {
        if($denominator->compare(0) === 0) {
            throw new DivisionByZeroError('Cannot divide a decimal by zero.');
        }

        $minimumScale = max(0, $numerator->scale - $denominator->scale);

        if($numerator->compare(0) === 0) {
            return $this->withNumber((new Number(0))->round($minimumScale), $precision);
        }

        $scale    = max($minimumScale, $precision - self::order($numerator) + self::order($denominator) + 1);
        $quotient = $numerator->div($denominator, $scale);

        if($quotient->mul($denominator)->compare($numerator) === 0) {
            return $this->arithmeticResult(self::trimScale($quotient, $minimumScale), $precision);
        }

        return $this->arithmeticResult($quotient, $precision);
    }

    /**
     * Round to the requested significant digits with ties away from zero.
     *
     * @param Number $number Exact or truncated value with at least one guard digit when needed.
     * @param int $precision Significant digits to retain.
     *
     * @return Number The rounded value.
     */
    private static function limitPrecision(Number $number, int $precision): Number
    {
        if($number->compare(0) === 0) {
            return $number;
        }

        $places = $precision - 1 - self::order($number);

        if($places >= $number->scale) {
            return $number;
        }

        $rounded     = $number->round($places, RoundingMode::HalfAwayFromZero);
        $resultScale = max(0, $precision - 1 - self::order($rounded));

        return $resultScale < $rounded->scale ? $rounded->round($resultScale) : $rounded;
    }

    /**
     * Find the base-ten exponent of a nonzero value's leading digit.
     *
     * @param Number $number Nonzero decimal.
     *
     * @return int The exponent, such as -3 for 0.0012.
     */
    private static function order(Number $number): int
    {
        $value = ltrim($number->value, '-');
        $point = strpos($value, '.');

        if($point === false || $value[0] !== '0') {
            return ($point === false ? strlen($value) : $point) - 1;
        }

        $fraction = substr($value, $point + 1);

        return strlen(ltrim($fraction, '0')) - strlen($fraction) - 1;
    }

    /**
     * Remove trailing fractional zeroes while retaining a preferred scale.
     *
     * @param Number $number Original number.
     * @param int $minimumScale Minimum fractional digits to retain.
     *
     * @return Number The same numeric value.
     */
    private static function trimScale(Number $number, int $minimumScale = 0): Number
    {
        if($number->scale === 0) {
            return $number;
        }

        $zeroes = strlen($number->value) - strlen(rtrim($number->value, '0'));
        $scale  = max($minimumScale, $number->scale - $zeroes);

        return $scale === $number->scale ? $number : $number->round($scale, RoundingMode::TowardsZero);
    }

    /**
     * Translate the supported integer rounding modes into BCMath's enum.
     *
     * @param int|RoundingMode $mode Requested mode.
     *
     * @return RoundingMode The native rounding mode.
     */
    private static function roundingMode(int|RoundingMode $mode): RoundingMode
    {
        return match($mode) {
            self::ROUND_HALF_UP => RoundingMode::HalfAwayFromZero,
            self::ROUND_HALF_DOWN => RoundingMode::HalfTowardsZero,
            self::ROUND_HALF_EVEN => RoundingMode::HalfEven,
            self::ROUND_HALF_ODD => RoundingMode::HalfOdd,
            self::ROUND_UP => RoundingMode::AwayFromZero,
            self::ROUND_DOWN => RoundingMode::TowardsZero,
            self::ROUND_CEILING => RoundingMode::PositiveInfinity,
            self::ROUND_FLOOR => RoundingMode::NegativeInfinity,
            default => $mode instanceof RoundingMode ? $mode : throw new InvalidArgumentException('Unsupported decimal rounding mode.'),
        };
    }

    /**
     * Guard against excessive expansion into fixed-point notation.
     *
     * @param int $places Requested scale, shift, exponent, or digit count.
     *
     * @return void
     */
    private static function checkPlaces(int $places): void
    {
        if($places < -self::MAX_PLACES || $places > self::MAX_PLACES) {
            throw new OverflowException('Decimal size exceeds the supported limit of ' . self::MAX_PLACES . ' places.');
        }
    }
}