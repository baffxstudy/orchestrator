<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResolveSlipRequest extends FormRequest
{
    public function authorize()
    {
        // Authorization handled upstream (middleware / policies). Allow here.
        return true;
    }

    public function rules()
    {
        return [
            'master_slip_id' => 'required|integer|exists:master_slips,id',
            'match_results' => 'required|array|min:1',
            'match_results.*.home_goals' => 'required|integer|min:0',
            'match_results.*.away_goals' => 'required|integer|min:0',
            'match_results.*.halftime_home_goals' => 'nullable|integer|min:0',
            'match_results.*.halftime_away_goals' => 'nullable|integer|min:0',
        ];
    }

    public function messages()
    {
        return [
            'master_slip_id.required' => 'master_slip_id is required',
            'match_results.required' => 'match_results array is required',
        ];
    }
}