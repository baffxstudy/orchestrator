<?php

declare(strict_types=1);

namespace App\Services\SlipResolution;

use InvalidArgumentException;

/**
 * Canonical outcome vocabulary for slip resolution.
 *
 * This class defines the exhaustive set of allowed result states for legs and slips.
 * All services (LegEvaluator, SlipResolver, PerformanceCalculator, StatsBuilder)
 * MUST reference outcomes from here instead of defining their own constants.
 *
 * @immutable
 */
final class Outcome
{
    /**
     * The prediction won - actual result matched prediction.
     */
    public const WON = 'won';

    /**
     * The prediction lost - actual result did not match prediction.
     */
    public const LOST = 'lost';

    /**
     * The prediction is void/refunded - match cancelled, postponed, or abandoned.
     */
    public const VOID = 'void';

    /**
     * The prediction cannot yet be resolved - match not finished or data unavailable.
     */
    public const PENDING = 'pending';

    /**
     * An error occurred while resolving - system error, data corruption, or unknown state.
     */
    public const ERROR = 'error';

    /**
     * Map of outcomes to their human-readable descriptions.
     */
    private const DESCRIPTIONS = [
        self::WON     => 'Prediction won',
        self::LOST    => 'Prediction lost',
        self::VOID    => 'Prediction voided',
        self::PENDING => 'Awaiting resolution',
        self::ERROR   => 'Resolution error',
    ];

    /**
     * Get all valid outcome constants.
     *
     * @return array<string>
     */
    public static function all(): array
    {
        return [
            self::WON,
            self::LOST,
            self::VOID,
            self::PENDING,
            self::ERROR,
        ];
    }

    /**
     * Get all valid finalized outcomes (excludes PENDING and ERROR).
     *
     * @return array<string>
     */
    public static function finalized(): array
    {
        return [
            self::WON,
            self::LOST,
            self::VOID,
        ];
    }

    /**
     * Get all valid winning outcomes (for payout calculation).
     *
     * @return array<string>
     */
    public static function winning(): array
    {
        return [self::WON];
    }

    /**
     * Get all valid losing outcomes (no payout).
     *
     * @return array<string>
     */
    public static function losing(): array
    {
        return [self::LOST, self::VOID];
    }

    /**
     * Check if a value is a valid outcome.
     *
     * @param string $value The outcome to validate
     * @return bool True if valid, false otherwise
     */
    public static function isValid(string $value): bool
    {
        return in_array($value, self::all(), true);
    }

    /**
     * Check if an outcome is finalized (won, lost, or void).
     *
     * @param string $outcome The outcome to check
     * @return bool True if finalized, false if pending or error
     */
    public static function isFinalized(string $outcome): bool
    {
        return in_array($outcome, self::finalized(), true);
    }

    /**
     * Check if an outcome is winning (eligible for payout).
     *
     * @param string $outcome The outcome to check
     * @return bool True if winning outcome
     */
    public static function isWinning(string $outcome): bool
    {
        return in_array($outcome, self::winning(), true);
    }

    /**
     * Check if an outcome is losing (no payout).
     *
     * @param string $outcome The outcome to check
     * @return bool True if losing outcome
     */
    public static function isLosing(string $outcome): bool
    {
        return in_array($outcome, self::losing(), true);
    }

    /**
     * Normalize arbitrary input into a valid outcome.
     * Falls back to ERROR if unknown.
     *
     * @param string|null $value The value to normalize
     * @return string A valid outcome constant
     */
    public static function normalize(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return self::ERROR;
        }

        $normalized = strtolower(trim($value));

        return self::isValid($normalized) ? $normalized : self::ERROR;
    }

    /**
     * Strictly validate and return outcome or throw exception.
     * Use when you need to enforce valid outcomes (e.g., API inputs).
     *
     * @param string $value The outcome to validate
     * @return string The validated outcome
     * @throws InvalidArgumentException If outcome is invalid
     */
    public static function validate(string $value): string
    {
        $normalized = strtolower(trim($value));

        if (!self::isValid($normalized)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid outcome "%s". Must be one of: %s',
                    $value,
                    implode(', ', self::all())
                )
            );
        }

        return $normalized;
    }

    /**
     * Get human-readable description for an outcome.
     *
     * @param string $outcome The outcome constant
     * @return string Human-readable description
     */
    public static function describe(string $outcome): string
    {
        return self::DESCRIPTIONS[$outcome] ?? 'Unknown outcome';
    }

    /**
     * Create a distribution array with zero counts for all outcomes.
     * Useful for initializing result tracking.
     *
     * @return array<string, int>
     */
    public static function emptyDistribution(): array
    {
        return array_fill_keys(self::all(), 0);
    }

    /**
     * Prevent instantiation - this is a static utility class.
     */
    private function __construct()
    {
        // Sealed class
    }
}