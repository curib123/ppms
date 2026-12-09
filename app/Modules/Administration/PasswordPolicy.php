<?php

declare(strict_types=1);

namespace App\Modules\Administration;

use DomainException;

/**
 * New credentials must fit the configured hasher without silent truncation.
 * Shield verifies existing credentials using their stored hashes.
 */
final class PasswordPolicy
{
    public const MIN_BYTES = 12;

    public static function maximumBytes(): int
    {
        // PASSWORD_DEFAULT resolves to PASSWORD_BCRYPT on the supported PHP runtime.
        return config('Auth')->hashAlgorithm === PASSWORD_BCRYPT ? 72 : 256;
    }

    public static function message(): string
    {
        return 'Passwords must contain ' . self::MIN_BYTES . '–' . self::maximumBytes() . ' UTF-8 bytes.';
    }

    public static function validate(mixed $password, bool $allowEmpty = false): string
    {
        if (!is_string($password)) {
            throw new DomainException(self::message());
        }
        if ($allowEmpty && $password === '') {
            return '';
        }
        if (!mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")) {
            throw new DomainException('Passwords must be valid UTF-8 text without null bytes.');
        }
        $bytes = strlen($password);
        if ($bytes < self::MIN_BYTES || $bytes > self::maximumBytes()) {
            throw new DomainException(self::message());
        }
        return $password;
    }
}
