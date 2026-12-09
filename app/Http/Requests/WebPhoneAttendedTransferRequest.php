<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class WebPhoneAttendedTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            // SIP Call-IDs: the call being transferred and the consult call.
            'call_id' => ['required', 'string', 'max:255'],
            'consult_call_id' => ['required', 'string', 'max:255', 'different:call_id'],
        ];
    }
}
