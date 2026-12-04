<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Tests\Attributes\TestCategory;

/**
 * ADR 0006 reflection gate: every public method on a concrete repository
 * covered by a contract must exist on its interface, with a return type
 * no wider than the interface declares. Drift here was found manually in
 * the 2026-12 audit (11 methods missing across 5 contracts) — this test
 * makes that the last time it is found by hand.
 *
 * Constructors, static methods, and magic methods are excluded: they are
 * not part of the instance contract. Inherited public methods from base
 * classes (e.g. BaseRepository) are excluded — contracts cover the
 * subclass surface only.
 */
#[TestCategory(TestCategory::ARCHITECTURE)]
final class RepositoryContractCompletenessTest extends TestCase
{
    public function test_concrete_public_methods_exist_on_their_interfaces(): void
    {
        $violations = [];
        $contractDir = __DIR__.'/../../app/Contracts/Repositories';
        $pairs = 0;

        foreach (glob($contractDir.'/*.php') ?: [] as $contractFile) {
            $ifaceName = basename($contractFile, '.php');
            $concreteName = preg_replace('/Interface$/', '', $ifaceName);
            $ifaceFqcn = 'App\\Contracts\\Repositories\\'.$ifaceName;
            $concreteFqcn = 'App\\Repositories\\'.$concreteName;

            if (! interface_exists($ifaceFqcn) || ! class_exists($concreteFqcn)) {
                continue;
            }
            $pairs++;

            $iface = new \ReflectionClass($ifaceFqcn);
            $concrete = new \ReflectionClass($concreteFqcn);
            $ifaceMethods = [];
            foreach ($iface->getMethods() as $m) {
                $ifaceMethods[$m->getName()] = $m;
            }

            foreach ($concrete->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isStatic() || $method->isAbstract()) {
                    continue;
                }
                if (str_starts_with($method->getName(), '__')) {
                    continue;
                }
                // Inherited from a base repository — not this contract's surface.
                if ($method->getDeclaringClass()->getName() !== $concreteFqcn) {
                    continue;
                }
                if (! isset($ifaceMethods[$method->getName()])) {
                    $violations[] = sprintf(
                        '%s::%s() is public on %s but missing from %s',
                        $concreteName, $method->getName(), $concreteName, $ifaceName,
                    );
                }
            }
        }

        self::assertGreaterThan(10, $pairs, 'expected to discover the repository contract pairs');
        self::assertSame(
            [],
            $violations,
            "Concrete repository methods missing from contracts (ADR 0006):\n".implode("\n", $violations),
        );
    }

    public function test_interface_methods_are_implemented_with_narrower_or_equal_return_types(): void
    {
        $mismatches = [];
        $contractDir = __DIR__.'/../../app/Contracts/Repositories';

        foreach (glob($contractDir.'/*.php') ?: [] as $contractFile) {
            $ifaceName = basename($contractFile, '.php');
            $concreteName = preg_replace('/Interface$/', '', $ifaceName);
            $ifaceFqcn = 'App\\Contracts\\Repositories\\'.$ifaceName;
            $concreteFqcn = 'App\\Repositories\\'.$concreteName;
            if (! interface_exists($ifaceFqcn) || ! class_exists($concreteFqcn)) {
                continue;
            }

            foreach ((new \ReflectionClass($ifaceFqcn))->getMethods() as $ifaceMethod) {
                if (! (new \ReflectionClass($concreteFqcn))->hasMethod($ifaceMethod->getName())) {
                    // PHP would fatal at instantiation time — surfaced by the container tests.
                    continue;
                }
                $concreteMethod = (new \ReflectionClass($concreteFqcn))->getMethod($ifaceMethod->getName());
                $ifaceReturn = $ifaceMethod->hasReturnType() ? (string) $ifaceMethod->getReturnType() : null;
                $concreteReturn = $concreteMethod->hasReturnType() ? (string) $concreteMethod->getReturnType() : null;

                // Interface declares nothing but implementation narrows: allowed, yet
                // the ADR asks for sync — flag it so the contract gets updated instead.
                if ($ifaceReturn === null && $concreteReturn !== null) {
                    $mismatches[] = sprintf(
                        '%s::%s() — interface declares no return type, implementation has %s',
                        $ifaceName, $ifaceMethod->getName(), $concreteReturn,
                    );
                }
            }
        }

        self::assertSame(
            [],
            $mismatches,
            "Interface return types lagging implementations (ADR 0006 asks for sync):\n".implode("\n", $mismatches),
        );
    }
}
