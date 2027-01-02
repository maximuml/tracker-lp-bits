<?php

declare(strict_types=1);

namespace App\Support\State;

use Illuminate\Container\Attributes\Scoped;

/**
 * Per-request static state for Category — container-flushed between
 * queue jobs / worker cycles via forgetScopedInstances(). Access
 * through instance(); reset() covers explicit flushes.
 */
#[Scoped]
final class CategoryState implements RequestScopedState
{
    /** @var array<int, array<string, mixed>>|null */
    public ?array $iconRows = null;

    /** @var array<int, array<string, mixed>>|null */
    public ?array $categoryRows = null;

    /** @var array<int|string, array{iconClass: string, name: string}> */
    public array $iconDataCache = [];

    public static function instance(): self
    {
        return app(self::class);
    }

    public function reset(): void
    {
        $this->iconRows = null;
        $this->categoryRows = null;
        $this->iconDataCache = [];
    }
}
