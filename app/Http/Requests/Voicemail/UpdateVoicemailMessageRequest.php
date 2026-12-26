<?php

declare(strict_types=1);

namespace App\Http\Requests\Voicemail;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Who may call is decided by VoicemailMessageController before this request is validated.
 */
class UpdateVoicemailMessageRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'state' => ['required', 'string', Rule::in(['new', 'heard'])],
        ];
    }
}
