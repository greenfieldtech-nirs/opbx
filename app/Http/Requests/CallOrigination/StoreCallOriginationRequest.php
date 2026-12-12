<?php

declare(strict_types=1);

namespace App\Http\Requests\CallOrigination;

use App\Models\ApiKey;
use App\Services\CallOrigination\CallOriginationException;
use Illuminate\Foundation\Http\FormRequest;

class StoreCallOriginationRequest extends FormRequest
{
    /** Only an organization API key may originate calls (ADR-0002). */
    public function authorize(): bool
    {
        return $this->user() instanceof ApiKey;
    }

    protected function failedAuthorization(): never
    {
        throw CallOriginationException::apiKeyRequired();
    }

    protected function prepareForValidation(): void
    {
        foreach (['origin', 'destination'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            // Plain ASCII digits with an optional leading +: the database collation would also match look-alike digits.
            'origin' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9]+$/'],
            'destination' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9]+$/'],
        ];
    }
}
