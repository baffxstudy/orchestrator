<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class ResolveSlipRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        // TODO: Add proper authorization logic based on your requirements
        // For now, allow all authenticated users
        return true;
    }

     /**
     * Get the validation rules that apply to the request.
     * Moves all validation from controller to here
     */
    public function rules(): array
    {
        return [
            'master_slip_id' => [
                'required',
                'integer',
                'exists:master_slips,id'
            ],
            'match_results' => [
                'required',
                'array',
                'min:1' // At least one match result required
            ],
            'match_results.*.home_goals' => [
                'required',
                'integer',
                'min:0',
                'max:50' // Reasonable upper limit
            ],
            'match_results.*.away_goals' => [
                'required',
                'integer',
                'min:0',
                'max:50'
            ],
            'match_results.*.halftime_home_goals' => [
                'nullable',
                'integer',
                'min:0',
                'max:50'
            ],
            'match_results.*.halftime_away_goals' => [
                'nullable',
                'integer',
                'min:0',
                'max:50'
            ],
        ];
    }

    /**
     * Custom error messages for better API responses
     */
    public function messages(): array
    {
        return [
            'master_slip_id.required' => 'Master slip ID is required.',
            'master_slip_id.exists' => 'The specified master slip does not exist.',
            'match_results.required' => 'Match results are required.',
            'match_results.array' => 'Match results must be an array.',
            'match_results.min' => 'At least one match result is required.',
            'match_results.*.home_goals.required' => 'Home goals are required for all matches.',
            'match_results.*.home_goals.min' => 'Home goals cannot be negative.',
            'match_results.*.home_goals.max' => 'Home goals seem unusually high.',
            'match_results.*.away_goals.required' => 'Away goals are required for all matches.',
            'match_results.*.away_goals.min' => 'Away goals cannot be negative.',
            'match_results.*.away_goals.max' => 'Away goals seem unusually high.',
            'match_results.*.halftime_home_goals.min' => 'Halftime home goals cannot be negative.',
            'match_results.*.halftime_away_goals.min' => 'Halftime away goals cannot be negative.',
        ];
    }

    /**
     * Handle failed validation by returning JSON response
     * This keeps API responses consistent
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422)
        );
    }

    /**
     * Custom validation logic after basic rules pass
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $matchResults = $this->match_results ?? [];
            
            // Validate halftime scores don't exceed fulltime scores
            foreach ($matchResults as $matchId => $result) {
                if (isset($result['halftime_home_goals']) && isset($result['home_goals'])) {
                    if ($result['halftime_home_goals'] > $result['home_goals']) {
                        $validator->errors()->add(
                            "match_results.{$matchId}.halftime_home_goals",
                            'Halftime home goals cannot exceed fulltime home goals.'
                        );
                    }
                }
                
                if (isset($result['halftime_away_goals']) && isset($result['away_goals'])) {
                    if ($result['halftime_away_goals'] > $result['away_goals']) {
                        $validator->errors()->add(
                            "match_results.{$matchId}.halftime_away_goals",
                            'Halftime away goals cannot exceed fulltime away goals.'
                        );
                    }
                }
            }
        });
    }
}
