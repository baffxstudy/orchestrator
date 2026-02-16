# CRITICAL FIX - PerformanceCalculator Update

## 🔥 Problem

`PerformanceCalculator` is referencing old constants:
```php
LegEvaluator::OUTCOME_WON  // ❌ DOESN'T EXIST ANYMORE
LegEvaluator::OUTCOME_LOST // ❌ DOESN'T EXIST ANYMORE
```

## ✅ Solution

Update `app/Services/SlipResolution/PerformanceCalculator.php`:

### **Find and Replace:**

```php
// OLD (❌ Remove these)
use App\Services\SlipResolution\LegEvaluator;

// References like:
LegEvaluator::OUTCOME_WON
LegEvaluator::OUTCOME_LOST
LegEvaluator::OUTCOME_VOID
LegEvaluator::OUTCOME_PENDING
```

```php
// NEW (✅ Add this)
use App\Services\SlipResolution\Outcome;

// Replace with:
Outcome::WON
Outcome::LOST
Outcome::VOID
Outcome::PENDING
Outcome::ERROR
```

---

## 📝 Specific Changes Needed

### **1. Import Statement**
```php
// At top of PerformanceCalculator.php
use App\Services\SlipResolution\Outcome;  // ✅ ADD THIS
```

### **2. buildLegPerformanceRow Method**
```php
// FIND:
$isCorrect = $legEval['outcome'] === LegEvaluator::OUTCOME_WON;

// REPLACE WITH:
$isCorrect = $legEval['outcome'] === Outcome::WON;
```

### **3. Any Other References**
Search for:
- `LegEvaluator::OUTCOME_`
- Replace with `Outcome::`

---

## 🔍 Example Fix

### **BEFORE:**
```php
<?php

namespace App\Services\SlipResolution;

use App\Services\SlipResolution\LegEvaluator;

class PerformanceCalculator
{
    public function buildLegPerformanceRow(...): array
    {
        $isCorrect = $legEval['outcome'] === LegEvaluator::OUTCOME_WON;
        
        return [
            'outcome' => $legEval['outcome'],
            'is_correct' => $isCorrect,
            // ...
        ];
    }
}
```

### **AFTER:**
```php
<?php

namespace App\Services\SlipResolution;

use App\Services\SlipResolution\Outcome;  // ✅ CHANGED

class PerformanceCalculator
{
    public function buildLegPerformanceRow(...): array
    {
        $isCorrect = $legEval['outcome'] === Outcome::WON;  // ✅ CHANGED
        
        return [
            'outcome' => $legEval['outcome'],
            'is_correct' => $isCorrect,
            // ...
        ];
    }
}
```

---

## ⚡ Quick Fix Command

```bash
# In your Laravel project root:

# Open the file
nano app/Services/SlipResolution/PerformanceCalculator.php

# Or use sed for quick replace:
sed -i 's/LegEvaluator::OUTCOME_/Outcome::/g' app/Services/SlipResolution/PerformanceCalculator.php
sed -i 's/use App\\Services\\SlipResolution\\LegEvaluator;/use App\\Services\\SlipResolution\\Outcome;/' app/Services/SlipResolution/PerformanceCalculator.php
```

---

## ✅ Verification

After fixing, run:
```bash
# Test the resolution
php artisan test --filter SlipResolution

# Or trigger manually
# Your logs should now show:
# [SLIP RESOLVER] Batch resolution complete
# distribution: {"won":X,"lost":Y,...} instead of all "error":50
```

---

## 🎯 Root Cause

When we refactored `LegEvaluator`, we removed the duplicate outcome constants and started using the canonical `Outcome` class. However, `PerformanceCalculator` was still referencing the old `LegEvaluator::OUTCOME_*` constants that no longer exist.

This is a **compile-time error** in PHP 8.1+ when using undefined class constants.

---

## 📋 Complete File Path

```
app/
└── Services/
    └── SlipResolution/
        ├── Outcome.php                    ✅ (Canonical source)
        ├── LegEvaluator.php               ✅ (Now uses Outcome::)
        ├── SlipResolver.php               ✅ (Now uses Outcome::)
        ├── PerformanceCalculator.php      ❌ (NEEDS FIX - still uses LegEvaluator::)
        └── ...
```

---

## 🚨 If You Don't Have PerformanceCalculator

If the file doesn't exist yet, here's a minimal working version:

```php
<?php

declare(strict_types=1);

namespace App\Services\SlipResolution;

use App\Models\GeneratedSlip;
use Carbon\Carbon;

final class PerformanceCalculator
{
    public function buildLegPerformanceRow(
        array $historical,
        $leg,
        array $legEval,
        int $index,
        array $matchResults,
        Carbon $resolvedAt
    ): array {
        return [
            'slip_id' => $historical['slip_id'],
            'leg_index' => $index,
            'market' => $legEval['market'],
            'selection' => $legEval['selection'],
            'odds' => $legEval['odds'],
            'actual_result' => $legEval['actual_result'],
            'outcome' => $legEval['outcome'],
            'is_correct' => $legEval['outcome'] === Outcome::WON,  // ✅
            'match_id' => $legEval['match_id'],
            'resolved_at' => $resolvedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    public function calculateSlipScore(
        GeneratedSlip $slip,
        string $result,
        float $payout,
        Carbon $resolvedAt
    ): float {
        if ($result === Outcome::WON) {  // ✅
            return 100.0;
        }
        if ($result === Outcome::LOST) {  // ✅
            return 0.0;
        }
        return 50.0; // Void/Pending
    }
}
```

---

**Fix this and your resolution should work!** 🚀