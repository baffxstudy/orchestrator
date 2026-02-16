<?php

declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\LegPerformance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Bulk writer for LegPerformance records.
 *
 * RESPONSIBILITY:
 * Efficiently insert leg performance data in batches while maintaining
 * referential integrity with HistoricalSlip records.
 *
 * DESIGN PRINCIPLES:
 * - Batch insertion for performance (100 rows per batch)
 * - Foreign key resolution via slip ID mapping
 * - Transactional safety
 * - Graceful degradation on missing references
 * - Clear logging for troubleshooting
 *
 * USAGE:
 * $writer->writeBatch($legRows, $slipIdMap);
 *
 * WHERE:
 * - $legRows: Array of leg performance data from SlipResolver
 * - $slipIdMap: [generated_slip_id => historical_slip_id] mapping
 */
final class LegPerformanceBatchWriter
{
    /**
     * Number of rows to insert per batch.
     * Optimized for MySQL performance and memory usage.
     */
    private const BATCH_SIZE = 100;

    /**
     * Maximum number of retries for failed batch insertions.
     */
    private const MAX_RETRIES = 3;

    /**
     * Write leg performance records in batches.
     *
     * @param array<int, array<string, mixed>> $legRows Leg performance data
     * @param array<int, int> $slipIdMap Mapping of generated_slip_id to historical_slip_id
     *
     * @return array{inserted: int, skipped: int, failed: int}
     *
     * @throws RuntimeException If batch writing fails critically
     */
    public function writeBatch(array $legRows, array $slipIdMap): array
    {
        if (empty($legRows)) {
            Log::info('[LEG PERF WRITER] No leg rows to write');

            return [
                'inserted' => 0,
                'skipped' => 0,
                'failed' => 0,
            ];
        }

        Log::info('[LEG PERF WRITER] Starting batch write', [
            'total_rows' => count($legRows),
            'mapping_size' => count($slipIdMap),
        ]);

        $stats = [
            'inserted' => 0,
            'skipped' => 0,
            'failed' => 0,
        ];

        $batch = [];
        $batchNumber = 1;

        foreach ($legRows as $index => $row) {
            // Resolve foreign key and normalize basic keys
            $resolvedRow = $this->resolveForeignKey($row, $slipIdMap);

            if ($resolvedRow === null) {
                $stats['skipped']++;
                Log::debug('[LEG PERF WRITER] Skipped row - missing FK or mapping', [
                    'index' => $index,
                    'row_preview_keys' => array_slice(array_keys($row), 0, 10),
                ]);
                continue;
            }

            // Validate structure quickly (will still be normalized later)
            if (!$this->validateRow($resolvedRow)) {
                $stats['skipped']++;
                Log::debug('[LEG PERF WRITER] Skipped row - invalid structure', [
                    'index' => $index,
                    'row_keys' => array_keys($resolvedRow),
                ]);
                continue;
            }

            $batch[] = $resolvedRow;

            // Flush when batch is full
            if (count($batch) >= self::BATCH_SIZE) {
                $result = $this->flushBatch($batch, $batchNumber);

                $stats['inserted'] += $result['inserted'];
                $stats['failed'] += $result['failed'];

                $batch = [];
                $batchNumber++;
            }
        }

        // Flush remaining rows
        if (!empty($batch)) {
            $result = $this->flushBatch($batch, $batchNumber);

            $stats['inserted'] += $result['inserted'];
            $stats['failed'] += $result['failed'];
        }

        Log::info('[LEG PERF WRITER] Batch write complete', $stats);

        return $stats;
    }

    /**
     * Resolve and attach historical_slip_id foreign key to leg row.
     *
     * Accepts rows that may include:
     * - 'generated_slip_id' (preferred)
     * - 'slip_id'
     * - or already include 'historical_slip_id'
     *
     * @param array<string, mixed> $row Leg performance row
     * @param array<int, int> $slipIdMap ID mapping
     *
     * @return array<string, mixed>|null Resolved row or null if FK cannot be resolved
     */
    private function resolveForeignKey(array $row, array $slipIdMap): ?array
    {
        // If historical_slip_id already present and valid, keep it
        if (!empty($row['historical_slip_id']) && is_numeric($row['historical_slip_id'])) {
            // Ensure it's integer
            $row['historical_slip_id'] = (int) $row['historical_slip_id'];
            // Clean temporary keys if present
            unset($row['generated_slip_id'], $row['leg_identifier']);
            return $row;
        }

        // Try to extract generated slip id from common keys
        $generatedSlipId = $row['generated_slip_id'] ?? $row['slip_id'] ?? null;

        if ($generatedSlipId === null) {
            Log::warning('[LEG PERF WRITER] Row missing slip identifier', [
                'row_keys' => array_keys($row),
            ]);

            return null;
        }

        // Lookup historical slip ID
        $historicalSlipId = $slipIdMap[(int) $generatedSlipId] ?? null;

        if ($historicalSlipId === null) {
            Log::warning('[LEG PERF WRITER] Missing historical slip FK', [
                'generated_slip_id' => $generatedSlipId,
                'available_mappings' => count($slipIdMap),
            ]);

            return null;
        }

        // Attach FK and clean up temporary identifiers
        $resolved = $row;
        $resolved['historical_slip_id'] = (int) $historicalSlipId;

        // Remove temporary keys if present
        unset($resolved['generated_slip_id'], $resolved['leg_identifier']);

        return $resolved;
    }

    /**
     * Insert a batch of rows into the database.
     *
     * Normalizes array and datetime fields before performing the insert.
     *
     * @param array<int, array<string, mixed>> $batch Rows to insert
     * @param int $batchNumber Batch sequence number for logging
     *
     * @return array{inserted: int, failed: int}
     */
    private function flushBatch(array $batch, int $batchNumber): array
    {
        $batchSize = count($batch);
        $retries = 0;

        // Normalize all rows before attempting insert
        $normalizedBatch = [];
        foreach ($batch as $row) {
            try {
                $normalizedBatch[] = $this->normalizeRowForInsert($row);
            } catch (\Throwable $e) {
                Log::warning('[LEG PERF WRITER] Row normalization failed', [
                    'error' => $e->getMessage(),
                    'row_preview_keys' => array_slice(array_keys($row), 0, 10),
                ]);
            }
        }

        while ($retries < self::MAX_RETRIES) {
            try {
                DB::transaction(function () use ($normalizedBatch) {
                    // Bulk insert normalized rows
                    LegPerformance::insert($normalizedBatch);
                });

                Log::debug('[LEG PERF WRITER] Batch inserted', [
                    'batch_number' => $batchNumber,
                    'rows' => $batchSize,
                ]);

                return [
                    'inserted' => $batchSize,
                    'failed' => 0,
                ];
            } catch (\Throwable $e) {
                $retries++;

                Log::warning('[LEG PERF WRITER] Batch insertion failed', [
                    'batch_number' => $batchNumber,
                    'rows' => $batchSize,
                    'retry' => $retries,
                    'error' => $e->getMessage(),
                ]);

                if ($retries >= self::MAX_RETRIES) {
                    Log::error('[LEG PERF WRITER] Batch permanently failed', [
                        'batch_number' => $batchNumber,
                        'rows' => $batchSize,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString(),
                    ]);

                    return [
                        'inserted' => 0,
                        'failed' => $batchSize,
                    ];
                }

                // Exponential backoff
                usleep(100000 * $retries); // 100ms, 200ms, 300ms
            }
        }

        return [
            'inserted' => 0,
            'failed' => $batchSize,
        ];
    }

    /**
     * Normalize a single row for DB insertion:
     * - JSON-encode array-like fields
     * - Format DateTimeInterface values to SQL datetime strings
     * - Cast booleans to integers
     * - Ensure numeric scalars are typed correctly
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRowForInsert(array $row): array
    {
        // JSON-encode array-like fields commonly used
        $jsonFields = [
            'match_metadata',
            'evaluation_data',
            'comparison_data',
        ];

        foreach ($jsonFields as $field) {
            if (array_key_exists($field, $row)) {
                if (is_array($row[$field]) || is_object($row[$field])) {
                    $encoded = json_encode($row[$field], JSON_UNESCAPED_UNICODE);
                    // Fallback to empty JSON object/string if encoding fails
                    $row[$field] = $encoded === false ? json_encode([]) : $encoded;
                } elseif ($row[$field] === null) {
                    $row[$field] = null;
                } else {
                    // already scalar (string), leave as-is
                }
            }
        }

        // Date/time normalization
        $dateFields = ['created_at', 'updated_at', 'evaluated_at', 'settled_at'];
        foreach ($dateFields as $f) {
            if (array_key_exists($f, $row) && $row[$f] instanceof \DateTimeInterface) {
                $row[$f] = $row[$f]->format('Y-m-d H:i:s');
            }
        }

        // Booleans -> integers
        foreach ($row as $k => $v) {
            if (is_bool($v)) {
                $row[$k] = $v ? 1 : 0;
            } elseif (is_float($v) || is_int($v) || is_string($v) || $v === null) {
                // acceptable scalar types
            } elseif (is_object($v)) {
                // Try to JSON encode objects (e.g. stdClass)
                $enc = json_encode($v, JSON_UNESCAPED_UNICODE);
                $row[$k] = $enc === false ? null : $enc;
            } elseif (is_array($v)) {
                // encode arrays not covered above
                $enc = json_encode($v, JSON_UNESCAPED_UNICODE);
                $row[$k] = $enc === false ? null : $enc;
            } else {
                // last resort convert to string
                $row[$k] = (string) $v;
            }
        }

        // Ensure integers are proper type for known keys
        if (isset($row['historical_slip_id'])) {
            $row['historical_slip_id'] = (int) $row['historical_slip_id'];
        }
        if (isset($row['match_id'])) {
            $row['match_id'] = (int) $row['match_id'];
        }
        if (isset($row['leg_position'])) {
            $row['leg_position'] = (int) $row['leg_position'];
        } elseif (isset($row['leg_index'])) {
            $row['leg_position'] = (int) $row['leg_index'];
            unset($row['leg_index']);
        }

        return $row;
    }

    /**
     * Validate leg performance row structure.
     *
     * Accepts either 'leg_position' or legacy 'leg_index'.
     *
     * @param array<string, mixed> $row
     * @return bool True if valid, false otherwise
     */
    private function validateRow(array $row): bool
    {
        $required = [
            'historical_slip_id',
            'market',
            'selection',
            'odds',
            'result',
            'match_id',
        ];

        // Accept either 'leg_position' or 'leg_index' (normalize later)
        if (!array_key_exists('leg_position', $row) && !array_key_exists('leg_index', $row)) {
            Log::debug('[LEG PERF WRITER] Row missing leg position/index', [
                'available_fields' => array_keys($row),
            ]);
            return false;
        }

        foreach ($required as $field) {
            if (!array_key_exists($field, $row)) {
                Log::debug('[LEG PERF WRITER] Row missing required field', [
                    'field' => $field,
                    'available_fields' => array_keys($row),
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * Write leg performances with validation and error tracking.
     *
     * Enhanced version with strict validation.
     *
     * @param array<int, array<string, mixed>> $legRows Leg performance data
     * @param array<int, int> $slipIdMap ID mapping
     *
     * @return array{inserted: int, skipped: int, failed: int, invalid: int}
     */
    public function writeBatchWithValidation(array $legRows, array $slipIdMap): array
    {
        if (empty($legRows)) {
            return [
                'inserted' => 0,
                'skipped' => 0,
                'failed' => 0,
                'invalid' => 0,
            ];
        }

        $stats = [
            'inserted' => 0,
            'skipped' => 0,
            'failed' => 0,
            'invalid' => 0,
        ];

        $batch = [];
        $batchNumber = 1;

        foreach ($legRows as $index => $row) {
            // Resolve FK
            $resolvedRow = $this->resolveForeignKey($row, $slipIdMap);

            if ($resolvedRow === null) {
                $stats['skipped']++;
                continue;
            }

            // Validate structure
            if (!$this->validateRow($resolvedRow)) {
                $stats['invalid']++;
                continue;
            }

            $batch[] = $resolvedRow;

            if (count($batch) >= self::BATCH_SIZE) {
                $result = $this->flushBatch($batch, $batchNumber);

                $stats['inserted'] += $result['inserted'];
                $stats['failed'] += $result['failed'];

                $batch = [];
                $batchNumber++;
            }
        }

        // Flush remaining
        if (!empty($batch)) {
            $result = $this->flushBatch($batch, $batchNumber);

            $stats['inserted'] += $result['inserted'];
            $stats['failed'] += $result['failed'];
        }

        Log::info('[LEG PERF WRITER] Validated batch write complete', $stats);

        return $stats;
    }
}