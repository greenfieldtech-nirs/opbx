<?php

declare(strict_types=1);

namespace App\Http\Requests\Extension;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallQueue;
use App\Models\DidNumber;
use App\Models\User;
use App\Rules\NotSipForwardTarget;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * Form request validator for creating a new extension.
 */
class StoreExtensionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        // Only Owner and PBX Admin can create extensions
        return $user->isOwner() || $user->isPBXAdmin();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();

        return [
            'extension_number' => [
                'required',
                'string',
                'regex:/^\d{3,5}$/',
                // Extension number must be unique within the organization
                Rule::unique('extensions', 'extension_number')->where(function ($query) use ($user) {
                    return $query->where('organization_id', $user->organization_id);
                }),
            ],
            'user_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where('organization_id', $this->user()?->organization_id),
            ],
            'default_caller_id_did_id' => ['nullable', 'integer', Rule::exists('did_numbers', 'id')->where('organization_id', $this->user()?->organization_id)],
            'type' => [
                'required',
                new Enum(ExtensionType::class),
            ],
            'status' => [
                'required',
                new Enum(UserStatus::class),
            ],
            'voicemail_enabled' => [
                'boolean',
            ],
            'configuration' => [
                'sometimes',
                'array',
            ],
            // Type-specific configuration validation
            'configuration.conference_room_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::CONFERENCE->value),
                'nullable',
                'integer',
            ],
            'configuration.ring_group_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::RING_GROUP->value),
                'nullable',
                'integer',
            ],
            'configuration.call_queue_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::QUEUE->value),
                'nullable',
                'integer',
                Rule::exists('call_queues', 'id')->where('organization_id', $this->user()?->organization_id),
            ],
            'configuration.ivr_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::IVR->value),
                'nullable',
                'integer',
            ],
            'configuration.ai_assistant_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::AI_ASSISTANT->value),
                'nullable',
                'integer',
                Rule::exists('ai_assistants', 'id')->where('organization_id', $this->user()?->organization_id),
            ],
            'configuration.ai_load_balancer_id' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::AI_LOAD_BALANCER->value),
                'nullable',
                'integer',
                Rule::exists('ai_assistant_load_balancers', 'id')->where('organization_id', $this->user()?->organization_id),
            ],
            'configuration.container_application_name' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::CUSTOM_LOGIC->value),
                'nullable',
                'string',
                'max:255',
            ],
            'configuration.container_block_name' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::CUSTOM_LOGIC->value),
                'nullable',
                'string',
                'max:255',
            ],
            'configuration.forward_to' => [
                Rule::requiredIf(fn () => $this->input('type') === ExtensionType::FORWARD->value),
                'nullable',
                'string',
                'max:50',
                new NotSipForwardTarget,
            ],
        ];
    }

    /**
     * Get custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'extension_number.required' => 'Extension number is required.',
            'extension_number.regex' => 'Extension number must be 3-5 digits.',
            'extension_number.unique' => 'This extension number is already in use within your organization.',
            'user_id.exists' => 'The selected user does not exist.',
            'type.required' => 'Extension type is required.',
            'status.required' => 'Extension status is required.',
            'voicemail_enabled.boolean' => 'Voicemail enabled must be true or false.',
            'configuration.required' => 'Configuration is required.',
            'configuration.conference_room_id.required_if' => 'Conference room ID is required for conference extensions.',
            'configuration.ring_group_id.required_if' => 'Ring group ID is required for ring group extensions.',
            'configuration.call_queue_id.required_if' => 'Call queue ID is required for call queue extensions.',
            'configuration.ivr_id.required_if' => 'IVR ID is required for IVR extensions.',
            'configuration.ai_assistant_id.required_if' => 'AI assistant selection is required for AI assistant extensions.',
            'configuration.ai_assistant_id.exists' => 'The selected AI assistant does not exist.',
            'configuration.ai_load_balancer_id.required_if' => 'AI Load Balancer selection is required for AI Load Balancer extensions.',
            'configuration.ai_load_balancer_id.exists' => 'The selected AI Load Balancer does not exist.',
            'configuration.container_application_name.required_if' => 'Container application name is required for custom logic extensions.',
            'configuration.container_block_name.required_if' => 'Container block name is required for custom logic extensions.',
            'configuration.forward_to.required_if' => 'Forward to destination is required for forward extensions.',
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        // Set default status if not provided
        if (! $this->has('status')) {
            $this->merge([
                'status' => UserStatus::ACTIVE->value,
            ]);
        }

        // Set default voicemail_enabled if not provided
        if (! $this->has('voicemail_enabled')) {
            $this->merge([
                'voicemail_enabled' => false,
            ]);
        }

        // Ensure configuration is at least an empty array
        if (! $this->has('configuration') || empty($this->input('configuration'))) {
            $this->merge([
                'configuration' => [],
            ]);
        }
    }

    /**
     * Configure the validator instance.
     *
     * @param  Validator  $validator
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $user = $this->user();
            $type = $this->input('type');
            $userId = $this->input('user_id');

            // If user_id is provided, ensure it belongs to the same organization
            if ($userId) {
                $targetUser = User::find($userId);
                if ($targetUser && $targetUser->organization_id !== $user->organization_id) {
                    $validator->errors()->add(
                        'user_id',
                        'The selected user does not belong to your organization.'
                    );
                }
            }

            // Validate default caller ID DID belongs to same organization.
            // DidNumber is org-scoped, so find() returns null for DIDs in other
            // organizations even though the exists rule (raw SQL) passes.
            $didId = $this->input('default_caller_id_did_id');
            if ($didId) {
                $did = DidNumber::find($didId);
                if (! $did || $did->organization_id !== $user->organization_id) {
                    $validator->errors()->add(
                        'default_caller_id_did_id',
                        'The selected caller ID does not belong to your organization.'
                    );
                }
            }

            // Non-USER type extensions should not have a user_id
            if ($type !== ExtensionType::USER->value && $userId) {
                $validator->errors()->add(
                    'user_id',
                    'User ID should only be set for user extensions.'
                );
            }

            // Voicemail can only be enabled for USER type extensions
            if ($this->input('voicemail_enabled') && $type !== ExtensionType::USER->value) {
                $validator->errors()->add(
                    'voicemail_enabled',
                    'Voicemail can only be enabled for user extensions.'
                );
            }

            // Validate AI Assistant belongs to same organization
            if ($type === ExtensionType::AI_ASSISTANT->value) {
                $aiAssistantId = $this->input('configuration.ai_assistant_id');
                if ($aiAssistantId) {
                    $aiAssistant = AiAssistant::find($aiAssistantId);
                    if ($aiAssistant && $aiAssistant->organization_id !== $user->organization_id) {
                        $validator->errors()->add(
                            'configuration.ai_assistant_id',
                            'The selected AI assistant does not belong to your organization.'
                        );
                    }
                }
            }

            // Validate AI Load Balancer belongs to same organization
            if ($type === ExtensionType::AI_LOAD_BALANCER->value) {
                $aiLoadBalancerId = $this->input('configuration.ai_load_balancer_id');
                if ($aiLoadBalancerId) {
                    $aiLoadBalancer = AiAssistantLoadBalancer::find($aiLoadBalancerId);
                    if ($aiLoadBalancer && $aiLoadBalancer->organization_id !== $user->organization_id) {
                        $validator->errors()->add(
                            'configuration.ai_load_balancer_id',
                            'The selected AI Load Balancer does not belong to your organization.'
                        );
                    }
                }
            }

            // Validate Call Queue belongs to same organization and is active
            if ($type === ExtensionType::QUEUE->value) {
                $callQueueId = $this->input('configuration.call_queue_id');
                if ($callQueueId) {
                    $callQueue = CallQueue::find($callQueueId);
                    if (! $callQueue || $callQueue->organization_id !== $user->organization_id) {
                        $validator->errors()->add(
                            'configuration.call_queue_id',
                            'The selected call queue does not belong to your organization.'
                        );
                    } elseif (! $callQueue->isActive()) {
                        $validator->errors()->add(
                            'configuration.call_queue_id',
                            'The selected call queue must be active.'
                        );
                    }
                }
            }
        });
    }
}
