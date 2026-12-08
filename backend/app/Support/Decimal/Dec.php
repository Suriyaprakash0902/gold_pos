<?php

namespace App\Support\Decimal;

use InvalidArgumentException;

/**
 * Arbitrary-precision decimal arithmetic on numeric strings (bcmath).
 * Never use PHP floats for money, weights or rates.
 */
final class Dec
{
    /** Intermediate precision for all calculations. */
    public const SCALE = 10;

    public static function of(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            // Only acceptable at the boundary (e.g. JSON numbers). Convert via fixed string to avoid exponent notation.
            $v = rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');
        }
        $s = trim((string) $v);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            throw new InvalidArgumentException("Invalid decimal value: {$s}");
        }

        return $s;
    }

    public static function add(mixed ...$vals): string
    {
        $r = '0';
        foreach ($vals as $v) {
            $r = bcadd($r, self::of($v), self::SCALE);
        }

        return self::trim($r);
    }

    public static function sub(mixed $a, mixed $b): string
    {
        return self::trim(bcsub(self::of($a), self::of($b), self::SCALE));
    }

    public static function mul(mixed $a, mixed $b): string
    {
        return self::trim(bcmul(self::of($a), self::of($b), self::SCALE));
    }

    public static function div(mixed $a, mixed $b): string
    {
        if (self::isZero($b)) {
            throw new InvalidArgumentException('Division by zero');
        }

        return self::trim(bcdiv(self::of($a), self::of($b), self::SCALE));
    }

    public static function percent(mixed $base, mixed $pct): string
    {
        return self::div(self::mul($base, $pct), '100');
    }

    public static function cmp(mixed $a, mixed $b): int
    {
        return bccomp(self::of($a), self::of($b), self::SCALE);
    }

    public static function gt(mixed $a, mixed $b): bool { return self::cmp($a, $b) > 0; }
    public static function gte(mixed $a, mixed $b): bool { return self::cmp($a, $b) >= 0; }
    public static function lt(mixed $a, mixed $b): bool { return self::cmp($a, $b) < 0; }
    public static function lte(mixed $a, mixed $b): bool { return self::cmp($a, $b) <= 0; }
    public static function isZero(mixed $a): bool { return self::cmp($a, '0') === 0; }
    public static function isNeg(mixed $a): bool { return self::cmp($a, '0') < 0; }

    public static function max(mixed $a, mixed $b): string { return self::gte($a, $b) ? self::of($a) : self::of($b); }
    public static function min(mixed $a, mixed $b): string { return self::lte($a, $b) ? self::of($a) : self::of($b); }
    public static function neg(mixed $a): string { return self::mul($a, '-1'); }
    public static function abs(mixed $a): string { return self::isNeg($a) ? self::neg($a) : self::of($a); }

    /** Round half away from zero to $places decimals; returns a fixed-scale string. */
    public static function round(mixed $v, int $places = 2): string
    {
        $v = self::of($v);
        $offset = '0.'.str_repeat('0', $places).'5';
        if ($places === 0) {
            $offset = '0.5';
        }
        $r = str_starts_with($v, '-') ? bcsub($v, $offset, $places) : bcadd($v, $offset, $places);

        return self::fix($r, $places);
    }

    /** Round to nearest multiple of $step (e.g. 1, 0.10). */
    public static function roundTo(mixed $v, mixed $step): string
    {
        if (self::isZero($step)) {
            return self::round($v, 2);
        }
        $units = self::round(self::div($v, $step), 0);

        return self::round(self::mul($units, $step), 2);
    }

    public static function money(mixed $v): string { return self::round($v, 2); }
    public static function weight(mixed $v): string { return self::round($v, 3); }
    public static function rate(mixed $v): string { return self::round($v, 6); }

    private static function fix(string $v, int $places): string
    {
        if ($v === '-0' || preg_match('/^-0\.0*$/', $v)) {
            $v = ltrim($v, '-');
        }
        if ($places === 0) {
            return explode('.', $v)[0];
        }
        [$i, $f] = array_pad(explode('.', $v, 2), 2, '');

        return $i.'.'.str_pad(substr($f, 0, $places), $places, '0');
    }

    private static function trim(string $v): string
    {
        if (str_contains($v, '.')) {
            $v = rtrim(rtrim($v, '0'), '.');
        }
        if ($v === '-0' || $v === '') {
            return '0';
        }

        return $v;
    }
}
