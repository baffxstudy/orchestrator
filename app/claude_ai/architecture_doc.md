# Slip Resolution System Architecture

## Overview
This system resolves football betting slips after matches complete, evaluating predictions against actual results to generate training data for machine learning models.

## Architecture Pattern: Service Layer + DTO

### Directory Structure
```
app/
├── Http/
│   ├── Controllers/Api/
│   │   └── SlipResolutionController.php          # HTTP layer - handles requests/responses
│   └── Requests/
│       └── ResolveSlipRequest.php                 # Request validation
└── Services/SlipResolution/
    ├── SlipResolutionService.php                  # Main orchestrator
    ├── MatchResultUpdater.php                     # Updates match scores
    ├── GeneratedSlipLoader.php                    # Loads slips from DB
    ├── SlipResolver.php                           # Core resolution logic
    ├── LegEvaluator.php                           # Market evaluation engine
    ├── PerformanceCalculator.php                  # Score calculations
    ├── HistoricalSlipWriter.php                   # Persists resolved slips
    ├── LegPerformanceBatchWriter.php              # Persists leg performances
    ├── ResolutionStatsBuilder.php                 # Statistics generation
    └── ResolutionResult.php                       # DTO for data transfer
```

## Request Flow

```
┌─────────────────┐
│   Frontend      │
│  POST /resolve  │
└────────┬────────┘
         │
         │ 1. HTTP Request
         ▼
┌──────────────────────────┐
│ SlipResolutionController │  ◄── Validates via ResolveSlipRequest
└────────┬─────────────────┘
         │
         │ 2. Delegates to Service
         ▼
┌──────────────────────────┐
│ SlipResolutionService    │  ◄── Main Orchestrator
│ (Coordinates flow)       │
└────────┬─────────────────┘
         │
         │ 3. Sequential Steps
         ▼
    ┌────────────────────────────────┐
    │ Step 1: MatchResultUpdater     │
    │ Updates match scores in DB     │
    └────────┬───────────────────────┘
             │
             ▼
    ┌────────────────────────────────┐
    │ Step 2: GeneratedSlipLoader    │
    │ Loads slips + legs from DB     │
    └────────┬───────────────────────┘
             │
             ▼
    ┌────────────────────────────────┐
    │ Step 3: SlipResolver           │
    │ ├─► LegEvaluator               │
    │ │   (Evaluates each market)    │
    │ └─► PerformanceCalculator      │
    │     (Calculates scores)        │
    │ Returns: ResolutionResult DTO  │
    └────────┬───────────────────────┘
             │
             ▼
    ┌────────────────────────────────┐
    │ Step 4: DB Transaction         │
    │ ├─► HistoricalSlipWriter       │
    │ │   (Creates historical_slips) │
    │ └─► LegPerformanceBatchWriter  │
    │     (Creates leg_performances) │
    └────────┬───────────────────────┘
             │
             ▼
    ┌────────────────────────────────┐
    │ Step 5: Update MasterSlip      │
    │ Sets resolved status + counts  │
    └────────┬───────────────────────┘
             │
             ▼
    ┌────────────────────────────────┐
    │ Step 6: ResolutionStatsBuilder │
    │ Generates summary stats        │
    └────────┬───────────────────────┘
             │
             ▼
┌──────────────────────────┐
│ Controller Returns JSON  │
│ Success/Error Response   │
└──────────────────────────┘
```

## Data Transfer Object (DTO)

### ResolutionResult DTO
Immutable value object carrying resolution data between services:

```php
ResolutionResult {
    - historicalSlips: array       // Array of slip data
    - legPerformances: array       // Array of leg performance data
    - resultDistribution: array    // [won, lost, void, error]
    - totalSlips: int
    - totalLegs: int
    
    + getHistoricalSlips(): array
    + getLegPerformances(): array
    + getResultDistribution(): array
    + getResolvedSlipCount(): int
    + getTotalLegCount(): int
}
```

**Why DTO?**
- Type safety: Prevents data corruption
- Validation: Built-in data integrity checks
- Single source of truth: All services use same data structure
- Immutability: Cannot be modified after creation

## Service Responsibilities

### 1. SlipResolutionService (Orchestrator)
**Single Responsibility:** Coordinates the resolution flow
- Calls services in correct order
- Manages database transactions
- Handles rollback on errors
- Does NOT contain business logic

### 2. MatchResultUpdater
**Single Responsibility:** Update match scores
- Finds matches by ID
- Updates home/away goals
- Updates halftime scores (if provided)
- Marks matches as completed

### 3. GeneratedSlipLoader
**Single Responsibility:** Load slips from database
- Eager loads `generatedSlips.legs.match`
- Returns collection of GeneratedSlip models
- No processing, just loading

### 4. SlipResolver
**Single Responsibility:** Resolve slips to outcomes
- Evaluates each leg via LegEvaluator
- Determines slip result (won/lost/void)
- Calculates payouts
- Returns ResolutionResult DTO
- Updates GeneratedSlip status

### 5. LegEvaluator
**Single Responsibility:** Evaluate betting markets
- Normalizes market types
- Evaluates 10+ market types:
  - Match Result (1X2)
  - Over/Under
  - BTTS (Both Teams To Score)
  - Correct Score
  - Asian Handicap
  - Draw No Bet
  - Double Chance
  - Halftime/Fulltime
  - Odd/Even
- Returns evaluation result with outcome + notes

### 6. PerformanceCalculator
**Single Responsibility:** Calculate performance scores
- Slip-level performance (0-100)
- Leg-level performance (0-100)
- Value score (edge calculation)
- No database access

### 7. HistoricalSlipWriter
**Single Responsibility:** Persist historical slips
- Creates HistoricalSlip records
- Returns ID mapping (generated_slip_id → historical_slip_id)
- Used by LegPerformanceBatchWriter for foreign keys

### 8. LegPerformanceBatchWriter
**Single Responsibility:** Persist leg performances
- Writes in batches of 100
- Resolves foreign keys via slip ID map
- Continues on individual failures

### 9. ResolutionStatsBuilder
**Single Responsibility:** Generate statistics
- Calculates win rates
- Computes ROI
- Aggregates performance metrics
- Returns formatted summary

## Database Transaction Strategy

```php
DB::transaction(function () {
    // Step 1: Write HistoricalSlips
    $slipMap = HistoricalSlipWriter->write();
    
    // Step 2: Write LegPerformances with FK references
    LegPerformanceBatchWriter->flush($slipMap);
});

// ✅ Both succeed or both rollback
// ✅ Data integrity guaranteed
```

## Error Handling Strategy

### Controller Level
```php
try {
    $result = $service->resolve(...);
    return success_response($result);
} catch (ModelNotFoundException $e) {
    return error_response('Not found', 404);
} catch (RuntimeException $e) {
    return error_response('Resolution failed', 500);
} catch (Exception $e) {
    return error_response('Unexpected error', 500);
}
```

### Service Level
```php
try {
    // Service logic
} catch (Exception $e) {
    Log::error(...);
    throw new RuntimeException('Service failed', 0, $e);
}
```

### Writer Level
```php
foreach ($items as $item) {
    try {
        // Write item
    } catch (Exception $e) {
        Log::error(...);
        // Continue with next item
    }
}
```

## Logging Strategy

All services log at key points:
- `[SERVICE NAME] Action description`
- INFO: Normal operations
- WARNING: Recoverable issues
- ERROR: Failures requiring attention

Example:
```
[CONTROLLER] Starting slip resolution
[MATCH UPDATER] Updated 5 matches
[SLIP RESOLVER] Resolving 100 slips
[LEG EVALUATOR] Match Result: won
[SLIP RESOLVED] slip_123 result=won payout=150.00
[HISTORICAL SLIP WRITER] Written 100 slips
[CONTROLLER] Slip resolution completed successfully
```

## Testing Strategy

### Unit Tests
- Test each service in isolation
- Mock dependencies
- Test edge cases

```php
// Example: LegEvaluator test
public function test_evaluates_match_result_home_win()
{
    $evaluator = new LegEvaluator();
    $leg = (object)['market' => 'match_result', 'selection' => 'home'];
    $result = $evaluator->evaluate($leg, ['1' => ['home_goals' => 2, 'away_goals' => 1]]);
    
    $this->assertEquals('won', $result['outcome']);
}
```

### Integration Tests
- Test service interactions
- Use test database
- Test transaction rollbacks

### End-to-End Tests
- Test full resolution flow
- Verify database state
- Check API responses

## Performance Considerations

1. **Batch Writing**: Legs written in batches of 100
2. **Eager Loading**: `with(['legs.match'])` prevents N+1 queries
3. **Single Transaction**: All writes in one transaction
4. **Early Exit**: Lost leg stops evaluation immediately

## API Endpoints

### 1. Resolve Slips
```http
POST /api/slips/resolve
Content-Type: application/json

{
  "master_slip_id": 123,
  "match_results": {
    "101": {
      "home_goals": 2,
      "away_goals": 1,
      "halftime_home_goals": 1,
      "halftime_away_goals": 0
    }
  }
}
```

Response:
```json
{
  "success": true,
  "message": "Slip resolved successfully",
  "data": {
    "master_slip": {
      "id": 123,
      "status": "resolved",
      "total_won": 45,
      "total_lost": 50,
      "total_void": 5
    },
    "resolution_summary": {
      "generated_slips": 100,
      "result_distribution": {...}
    }
  }
}
```

### 2. Get Historical Slips
```http
GET /api/slips/{master_slip_id}/historical?result=won&sort_by=performance_score
```

### 3. Get Single Historical Slip
```http
GET /api/slips/historical/{id}
```

### 4. Get Resolution Stats
```http
GET /api/slips/{master_slip_id}/stats
```

### 5. Delete Historical Slips
```http
DELETE /api/slips/{master_slip_id}/historical
```

## Key Design Decisions

### Why Service Layer?
- **Testability**: Each service tested independently
- **Maintainability**: Single responsibility per service
- **Reusability**: Services can be used by other controllers
- **Scalability**: Easy to add new features

### Why DTO?
- **Type Safety**: Prevents data corruption
- **Validation**: Ensures data integrity
- **Documentation**: Clear data structure
- **Refactoring**: Easy to change internal structure

### Why Transaction?
- **Data Integrity**: All or nothing
- **ML Dataset Quality**: No partial data
- **Rollback Safety**: Easy recovery from errors

### Why Eager Loading?
- **Performance**: Prevents N+1 queries
- **Database Load**: Fewer queries
- **Response Time**: Faster API responses

## Migration from Old Code

The old `SlipResolutionRefactored.php` contained:
- 1000+ lines in one file
- Mixed concerns (HTTP + business logic + database)
- Hard to test
- Hard to maintain

New architecture:
- 9 focused service files
- Clear separation of concerns
- Easy to test
- Easy to extend

## Future Enhancements

1. **Queue Resolution**: Move to background jobs for large datasets
2. **Event System**: Dispatch events on resolution completion
3. **Cache Statistics**: Cache frequently accessed stats
4. **Parallel Processing**: Resolve multiple slips concurrently
5. **Webhook Notifications**: Notify external systems on completion

## Maintenance Guide

### Adding a New Market Type

1. Add to `LegEvaluator::normalizeMarketType()`
2. Add evaluation method `evaluateNewMarket()`
3. Add to match statement in `evaluate()`
4. Add tests

### Modifying Performance Calculation

1. Update `PerformanceCalculator` methods
2. Keep calculation logic isolated
3. Update tests

### Adding New Statistics

1. Update `ResolutionStatsBuilder::build()`
2. Add to response transformation
3. Document in API docs

## Troubleshooting

### Issue: Slips marked as error
**Check**: `storage/logs/laravel.log` for `[SLIP RESOLUTION FAILED]`

### Issue: Database constraint violation
**Check**: Ensure transaction wraps all writes

### Issue: Slow resolution
**Check**: Enable query logging, look for N+1 queries

### Issue: Incorrect market evaluation
**Check**: `LegEvaluator` logs for specific market
