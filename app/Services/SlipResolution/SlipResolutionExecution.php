<?php

declare(strict_types=1);

namespace App\Services\SlipResolution\Exceptions;

use RuntimeException;

/**
 * Exception thrown when slip resolution encounters critical errors.
 *
 * This exception should be thrown for:
 * - Invalid input data structures
 * - Missing required dependencies
 * - System-level failures
 *
 * Individual slip failures should NOT throw this exception.
 * Instead, they should be caught and logged, with an ERROR outcome recorded.
 */
class SlipResolutionException extends RuntimeException
{
    /**
     * Create exception for missing match results.
     */
    public static function missingMatchResults(string $matchId): self
    {
        return new self(
            sprintf('Match results not found for match ID: %s', $matchId)
        );
    }

    /**
     * Create exception for invalid match result structure.
     */
    public static function invalidMatchResultStructure(string $matchId): self
    {
        return new self(
            sprintf('Invalid match result structure for match ID: %s', $matchId)
        );
    }

    /**
     * Create exception for missing leg data.
     */
    public static function missingLegData(int $slipId): self
    {
        return new self(
            sprintf('Slip %d has no legs to evaluate', $slipId)
        );
    }

    /**
     * Create exception for invalid outcome value.
     */
    public static function invalidOutcome(string $outcome): self
    {
        return new self(
            sprintf('Invalid outcome value: %s', $outcome)
        );
    }

    /**
     * Create exception for data integrity violation.
     */
    public static function dataIntegrityViolation(string $message): self
    {
        return new self(
            sprintf('Data integrity violation: %s', $message)
        );
    }
}