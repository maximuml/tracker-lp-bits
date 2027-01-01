<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

#[TestCategory(TestCategory::PURE_UNIT)]
final class CastTest extends TestCase
{
    public function test_to_int_casts_numeric_values(): void
    {
        $this->assertSame(5, Cast::toInt(5));
        $this->assertSame(5, Cast::toInt('5'));
        $this->assertSame(5, Cast::toInt(5.9));
        $this->assertSame(-3, Cast::toInt('-3'));
    }

    public function test_to_int_returns_zero_for_non_numeric(): void
    {
        $this->assertSame(0, Cast::toInt(null));
        $this->assertSame(0, Cast::toInt('abc'));
        $this->assertSame(0, Cast::toInt(''));
        $this->assertSame(0, Cast::toInt([]));
        $this->assertSame(0, Cast::toInt(false));
        $this->assertSame(0, Cast::toInt(new \stdClass));
    }

    public function test_to_str_casts_scalar_values(): void
    {
        $this->assertSame('abc', Cast::toStr('abc'));
        $this->assertSame('5', Cast::toStr(5));
        $this->assertSame('1', Cast::toStr(true));
        $this->assertSame('5.5', Cast::toStr(5.5));
    }

    public function test_to_str_returns_empty_for_non_scalar(): void
    {
        $this->assertSame('', Cast::toStr(null));
        $this->assertSame('', Cast::toStr([]));
        $this->assertSame('', Cast::toStr(new \stdClass));
    }

    public function test_to_float_casts_numeric_values(): void
    {
        $this->assertSame(5.5, Cast::toFloat(5.5));
        $this->assertSame(5.0, Cast::toFloat('5'));
        $this->assertSame(5.5, Cast::toFloat('5.5'));
    }

    public function test_to_float_returns_zero_for_non_numeric(): void
    {
        $this->assertSame(0.0, Cast::toFloat(null));
        $this->assertSame(0.0, Cast::toFloat([]));
        $this->assertSame(0.0, Cast::toFloat('abc'));
        $this->assertSame(0.0, Cast::toFloat(new \stdClass));
    }
}
