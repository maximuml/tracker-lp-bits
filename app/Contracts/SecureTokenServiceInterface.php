<?php

declare(strict_types=1);

namespace App\Contracts;

interface SecureTokenServiceInterface
{
    public function generate(): string;

    public function digest(string $token): string;

    /**
     * @param  array<string, mixed>  $extraUpdate
     * @return array<string, mixed>|null
     */
    public function consume(string $table, string $token, array $extraUpdate = []): ?array;

    /** @return array<string, mixed>|null */
    public function verify(string $table, string $token): ?array;

    /** @param  array<string, mixed>  $extra */
    public function store(string $table, string $token, array $extra = []): int;

    public function emailChangeDigest(string $token, string $email): string;

    public function verifyEmailChangeToken(string $storedSecret, string $email, string $token): bool;

    public function revokeUnconsumed(string $table, int $userId): void;
}
