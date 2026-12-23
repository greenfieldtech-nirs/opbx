<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\WebPhone\WebPhoneSettingsService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebPhoneSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'auto_answer' => ['required', 'boolean'],
            'keep_alive' => ['required', 'boolean'],
            'refresh_on_hangup' => ['required', 'boolean'],
            'options_ping' => ['required', 'integer', Rule::in(WebPhoneSettingsService::OPTIONS_PING_INTERVALS)],
        ];
    }

    /** @return array<string, bool|int> */
    public function settings(): array
    {
        $settings = array_map('boolval', $this->safe()->except('options_ping'));
        $settings['options_ping'] = (int) $this->validated('options_ping');

        return $settings;
    }
}
