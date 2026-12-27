<?php

declare(strict_types=1);

namespace App\Http\Requests\CallOrigination;

use App\Models\ApiKey;
use App\Services\CallOrigination\CallOriginationException;
use Illuminate\Foundation\Http\FormRequest;

class ShowCallOriginationRequest extends FormRequest
{
    /** Only an organization API key may read call originations (ADR-0002). */
    public function authorize(): bool
    {
        return $this->user() instanceof ApiKey;
    }

    protected function failedAuthorization(): never
    {
        throw CallOriginationException::apiKeyRequired();
    }

    /** @return array<string, never> */
    public function rules(): array
    {
        return [];
    }
}
