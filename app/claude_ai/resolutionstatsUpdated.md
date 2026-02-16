# Resolution Statistics Routes

## Complete Route Definition

Add this to your `routes/api.php`:

```php
use App\Http\Controllers\Api\SlipResolutionStatsController;

// Resolution Statistics Route
Route::get(
    'master-slips/{masterSlipId}/resolution-stats',
    [SlipResolutionStatsController::class, 'getResolutionStats']
)->name('master-slips.resolution-stats');
```

---

## API Endpoint

### **GET** `/api/master-slips/{masterSlipId}/resolution-stats`

#### **Description:**
Get comprehensive resolution statistics for a master slip with optional filtering.

#### **Path Parameters:**
- `masterSlipId` (integer, required) - The master slip ID

#### **Query Parameters (all optional):**
| Parameter | Type | Description | Example |
|-----------|------|-------------|---------|
| `date_from` | date | Filter from date | `2026-01-01` |
| `date_to` | date | Filter to date | `2026-01-31` |
| `risk_level` | string | Filter by risk level | `low`, `medium`, `high` |
| `result` | string | Filter by outcome | `won`, `lost`, `void`, `error` |
| `min_performance` | float | Minimum performance score | `0.7` |
| `max_performance` | float | Maximum performance score | `1.0` |
| `variation_type` | string | Filter by variation type | `core`, `aggressive` |

---

## Request Examples

### **Basic Request (No Filters)**
```bash
GET /api/master-slips/21/resolution-stats
```

### **With Date Range Filter**
```bash
GET /api/master-slips/21/resolution-stats?date_from=2026-01-01&date_to=2026-01-31
```

### **Filter by Risk Level**
```bash
GET /api/master-slips/21/resolution-stats?risk_level=high
```

### **Filter by Result**
```bash
GET /api/master-slips/21/resolution-stats?result=won
```

### **Multiple Filters**
```bash
GET /api/master-slips/21/resolution-stats?risk_level=medium&result=won&min_performance=0.8
```

### **Using cURL**
```bash
curl -X GET "http://localhost/api/master-slips/21/resolution-stats?risk_level=high&result=won" \
  -H "Accept: application/json"
```

### **Using JavaScript (Fetch)**
```javascript
const masterSlipId = 21;
const filters = {
  risk_level: 'high',
  result: 'won',
  date_from: '2026-01-01',
  date_to: '2026-01-31'
};

const params = new URLSearchParams(filters);
const response = await fetch(`/api/master-slips/${masterSlipId}/resolution-stats?${params}`);
const data = await response.json();

console.log(data);
```

### **Using Axios**
```javascript
const response = await axios.get(`/api/master-slips/21/resolution-stats`, {
  params: {
    risk_level: 'high',
    result: 'won',
    min_performance: 0.8
  }
});

console.log(response.data);
```

---

## Response Structure

### **Success Response (200)**
```json
{
  "success": true,
  "data": {
    "summary": {
      "total_slips": 50,
      "won_slips": 35,
      "lost_slips": 10,
      "void_slips": 3,
      "error_slips": 2,
      "win_rate": 70.0,
      "total_staked": 700.0,
      "total_payout": 2450.5,
      "total_profit": 1750.5,
      "roi": 250.07
    },
    "market_performance": [
      {
        "market": "MATCH_RESULT",
        "selection": "Home",
        "total": 45,
        "won": 32,
        "success_rate": 71.11
      },
      {
        "market": "BTTS",
        "selection": "Yes",
        "total": 30,
        "won": 22,
        "success_rate": 73.33
      }
    ],
    "average_performance_score": 0.82,
    "risk_level_performance": {
      "low": {
        "total_slips": 15,
        "won_slips": 12,
        "win_rate": 80.0,
        "average_performance_score": 0.85,
        "total_staked": 200.0,
        "total_payout": 650.0,
        "profit": 450.0
      },
      "medium": {
        "total_slips": 25,
        "won_slips": 18,
        "win_rate": 72.0,
        "average_performance_score": 0.78,
        "total_staked": 350.0,
        "total_payout": 1200.0,
        "profit": 850.0
      },
      "high": {
        "total_slips": 10,
        "won_slips": 5,
        "win_rate": 50.0,
        "average_performance_score": 0.65,
        "total_staked": 150.0,
        "total_payout": 600.5,
        "profit": 450.5
      }
    },
    "master_slip": {
      "id": 21,
      "name": "Premier League Accumulator",
      "resolution_state": "resolved",
      "resolved_at": "2026-01-27T03:32:31.000000Z"
    },
    "filters_applied": {
      "risk_level": "high",
      "result": "won"
    }
  }
}
```

### **Not Found Response (404)**
```json
{
  "success": false,
  "message": "No resolution data found for master slip 21"
}
```

### **Server Error Response (500)**
```json
{
  "success": false,
  "message": "Failed to get resolution statistics"
}
```

---

## Frontend Integration Example

### **React/TypeScript**
```typescript
interface ResolutionStatsFilters {
  date_from?: string;
  date_to?: string;
  risk_level?: 'low' | 'medium' | 'high';
  result?: 'won' | 'lost' | 'void' | 'error';
  min_performance?: number;
  max_performance?: number;
  variation_type?: string;
}

async function getResolutionStats(
  masterSlipId: number, 
  filters?: ResolutionStatsFilters
) {
  const params = new URLSearchParams(
    Object.entries(filters || {})
      .filter(([_, v]) => v !== undefined)
      .map(([k, v]) => [k, String(v)])
  );

  const response = await fetch(
    `/api/master-slips/${masterSlipId}/resolution-stats?${params}`,
    {
      headers: { 'Accept': 'application/json' }
    }
  );

  if (!response.ok) {
    throw new Error('Failed to fetch stats');
  }

  return response.json();
}

// Usage
const stats = await getResolutionStats(21, {
  risk_level: 'high',
  result: 'won',
  min_performance: 0.8
});
```

---

## Testing

### **PHPUnit Test Example**
```php
public function test_gets_resolution_stats_successfully()
{
    $masterSlip = MasterSlip::factory()->create();
    HistoricalSlip::factory()->count(10)->create([
        'master_slip_id' => $masterSlip->id,
        'result' => 'won',
    ]);

    $response = $this->getJson("/api/master-slips/{$masterSlip->id}/resolution-stats");

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'data' => [
                'summary' => [
                    'total_slips' => 10,
                    'won_slips' => 10,
                ],
            ],
        ]);
}

public function test_filters_by_risk_level()
{
    $masterSlip = MasterSlip::factory()->create();
    HistoricalSlip::factory()->count(5)->create([
        'master_slip_id' => $masterSlip->id,
        'risk_level' => 'high',
    ]);

    $response = $this->getJson(
        "/api/master-slips/{$masterSlip->id}/resolution-stats?risk_level=high"
    );

    $response->assertOk()
        ->assertJsonPath('data.summary.total_slips', 5)
        ->assertJsonPath('data.filters_applied.risk_level', 'high');
}
```

---

## Notes

- All filters are optional
- Multiple filters can be combined
- Date filters use `settled_at` column
- Results are ordered by `settled_at DESC`
- Market performance shows top 10 markets by success rate
- Risk performance returns `null` for levels with no data
- Response structure is consistent with legacy endpoint

---

**Route Name:** `master-slips.resolution-stats`  
**Method:** `GET`  
**Controller:** `SlipResolutionStatsController@getResolutionStats`  
**Middleware:** None specified (add as needed)