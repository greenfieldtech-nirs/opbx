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

        // The header joins the validated input so its length rule answers like every other field.
        // An empty or whitespace header is no key at all.
        $idempotencyKey = trim((string) $this->header('Idempotency-Key'));
        $this->merge(['idempotency_key' => $idempotencyKey === '' ? null : $idempotencyKey]);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            // The value's form is judged by OriginationClassifier, which answers with the contract's error codes.
            'origin' => ['required', 'string', 'max:32'],
            'destination' => ['required', 'string', 'max:32'],
            'idempotency_key' => ['nullable', 'string', 'min:1', 'max:255'],
        ];
    }
}
