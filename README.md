# BCMath Decimal

A Composer library for projects migrating from the PECL Decimal 1.5.x extension. It provides an immutable `BcMathDecimal\Decimal` class backed by `BcMath\Number`. It requires PHP 8.4 or later in the PHP 8 series and the BCMath extension.

## Try it in an existing project

Add this entry to your application's `repositories` array in `composer.json`. Set `url` to the path to this checkout.

```json
{
    "type": "path",
    "url": "../bcmath-decimal",
    "options": {
        "versions": {
            "bcmath-decimal/bcmath-decimal": "dev-main"
        }
    }
}
```

Replace your application's requirements for `ext-decimal` and `php-decimal/php-decimal`, if present, with `"bcmath-decimal/bcmath-decimal": "dev-main"`. Update the application's Composer lock file. If a dependency still requires `ext-decimal`, migrate or replace that dependency before disabling the PECL extension.

Change imports from `use Decimal\Decimal;` to `use BcMathDecimal\Decimal;`. Change any fully qualified class names too.

```php
use BcMathDecimal\Decimal;

$price = new Decimal('1234.50');
$total = $price->mul('1.25');
$limit = new Decimal('1500.00');

if($total->compareTo($limit) > 0) {
    echo $total->toFixed(2, true); // 1,543.13
}
```

## Update operators and casts

PHP gives native extensions control over how operators work on their objects. The wrapper uses ordinary PHP object rules, so migrate all numeric operator expressions involving decimals, including overloaded comparisons that still run. [PHP BCMath RFC](https://wiki.php.net/rfc/support_object_type_in_bcmath)

| Existing expression | Replacement |
| --- | --- |
| `$a > $b` | `$a->compareTo($b) > 0` |
| `$a < $b`, `$a >= $b`, `$a <= $b` | Compare `$a->compareTo($b)` with zero using the same operator |
| `$a <=> $b` | `$a->compareTo($b)` |
| `$a == $b`, `$a != $b` | `$a->equals($b)`, `!$a->equals($b)` |
| `$a + $b`, `$a - $b`, `$a * $b`, `$a / $b` | `$a->add($b)`, `$a->sub($b)`, `$a->mul($b)`, `$a->div($b)` |
| `$a += $b` | `$a = $a->add($b)` |
| `$a % $b`, `$a ** $b`, `-$a` | `$a->mod($b)`, `$a->pow($b)`, `$a->negate()` |
| `(int) $a`, `(float) $a` | `$a->toInt()`, `$a->toFloat()` |

For a comparison such as `$limit < $a` where the Decimal is on the right, reverse it to `$a->compareTo($limit) > 0`. Use a comparator such as `static fn(Decimal $a, Decimal $b): int => $a->compareTo($b)` when sorting. PHP string casts and JSON encoding produce decimal strings.

## Check comparisons with PHPStan

If your application uses PHPStan 2.x, add this rule to its `phpstan.neon` or `phpstan.neon.dist`.

```neon
rules:
    - BcMathDecimal\PHPStan\DecimalComparisonRule
```

Run your usual PHPStan analysis to flag `<`, `>`, `<=`, `>=`, `<=>`, `==`, `!=`, and `<>` when either operand has a known `BcMathDecimal\Decimal` type. The rule also catches typed unions that include a Decimal and allows strict identity checks (`===` and `!==`). Comparisons involving only `mixed` or other unknown types may escape the check. The diagnostic identifier is `bcmathDecimal.comparisonOperator`.

## Supported behaviour

- The `Decimal` constructor accepts integers, decimal strings including scientific notation, and other wrapper instances. Pass quantities as strings to preserve their digits.
- Arithmetic uses significant digits, with a default precision of 28. Construction and arithmetic round halfway values away from zero when reducing to that precision. This can change results on ties compared with PECL Decimal 1.5.x, which rounds ties to even. Scalars in arithmetic inherit the object's precision and operations between decimals use the higher precision. The library rounds inputs to the requested precision without emitting the PECL extension's loss-of-digits warning.
- `add()`, `sub()`, `mul()`, `div()`, `mod()`, `rem()`, `pow()` for integer exponents, `sqrt()`, `shift()`, `sum()`, and `avg()` are available.
- `round()`, `floor()`, `ceil()`, `truncate()`, `trim()`, and `toFixed()` support rounding and formatting. By default, `round()` and `toFixed()` round halfway values away from zero, so `2.5` becomes `3` and `-2.5` becomes `-3`. Pass `Decimal::ROUND_HALF_EVEN` for the PECL Decimal 1.5.x default. Pass rounding constants by name or use PHP's `RoundingMode` enum. Raw integer values from other libraries or persisted settings may have different meanings.
- `compareTo()` and `equals()` follow the documented Decimal 1.x precision tie-break when two Decimal objects have the same value. With a numeric string or integer, comparison uses the full scalar value. [PECL Decimal documentation](https://php-decimal.github.io/#comparing)

The wrapper handles finite values and normalizes negative zero. It supports precision from 1 through 10,000 and limits parsed digits and explicit places to 100,000. Fixed-point strings and JSON may differ from PECL Decimal's scientific notation, and serialized PECL objects use a different class and format. Persist the decimal string and precision separately when moving stored values between implementations. Fractional powers, `ln()`, `log10()`, `exp()`, and the PECL `Number` and `Rational` types are outside this package's API.

Run the tests with `composer test` or `php tests/decimal.php` from this checkout.