<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IvrDestinationType;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

class IvrMenuOption extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'ivr_menu_id',
        'input_digits',
        'description',
        'destination_type',
        'destination_id',
        'priority',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'destination_type' => IvrDestinationType::class,
            'priority' => 'integer',
        ];
    }

    /**
     * Get the IVR menu that owns this option.
     */
    public function ivrMenu(): BelongsTo
    {
        return $this->belongsTo(IvrMenu::class);
    }

    /**
     * Get the destination model (polymorphic relationship).
     */
    public function destination()
    {
        return match ($this->destination_type) {
            IvrDestinationType::EXTENSION => $this->belongsTo(Extension::class, 'destination_id'),
            IvrDestinationType::RING_GROUP => $this->belongsTo(RingGroup::class, 'destination_id'),
            IvrDestinationType::CONFERENCE_ROOM => $this->belongsTo(ConferenceRoom::class, 'destination_id'),
            IvrDestinationType::IVR_MENU => $this->belongsTo(IvrMenu::class, 'destination_id'),
            IvrDestinationType::AI_ASSISTANT => $this->belongsTo(AiAssistant::class, 'destination_id'),
            IvrDestinationType::AI_LOAD_BALANCER => $this->belongsTo(AiAssistantLoadBalancer::class, 'destination_id'),
            IvrDestinationType::BUSINESS_HOURS => $this->belongsTo(BusinessHoursSchedule::class, 'destination_id'),
            default => null,
        };
    }

    /**
     * Get destination with smart lookup.
     * For extensions, destination_id is treated as extension number.
     * For other types, it's treated as ID.
     */
    public function getDestinationWithFallback(?IvrMenu $ivrMenu = null)
    {
        $ivrMenu = $ivrMenu ?? $this->ivrMenu;

        if (! $ivrMenu) {
            Log::error('IVR Option: IVR menu is null when trying to access organization_id');

            return null;
        }

        $orgId = $ivrMenu->organization_id;

        return match ($this->destination_type) {
            IvrDestinationType::EXTENSION => Extension::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::AI_ASSISTANT => AiAssistant::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::RING_GROUP => RingGroup::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::CALL_QUEUE => CallQueue::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::CONFERENCE_ROOM => ConferenceRoom::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::IVR_MENU => IvrMenu::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::AI_LOAD_BALANCER => AiAssistantLoadBalancer::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            IvrDestinationType::BUSINESS_HOURS => BusinessHoursSchedule::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $orgId)
                ->where('id', $this->destination_id)
                ->first(),
            default => null,
        };
    }

    /**
     * Get the destination name for display.
     */
    public function getDestinationName(): string
    {
        if (in_array($this->destination_type, [IvrDestinationType::HANGUP, IvrDestinationType::UNAVAILABLE], true)) {
            return $this->destination_type->label();
        }

        $destination = $this->destination()->first();

        if (! $destination) {
            return 'Invalid Destination';
        }

        return match ($this->destination_type) {
            IvrDestinationType::EXTENSION => "Ext {$destination->extension_number} - ".($destination->name ?: 'Unassigned'),
            IvrDestinationType::RING_GROUP => "Ring Group: {$destination->name}",
            IvrDestinationType::CONFERENCE_ROOM => "Conference: {$destination->name}",
            IvrDestinationType::IVR_MENU => "IVR Menu: {$destination->name}",
            IvrDestinationType::AI_ASSISTANT => 'AI Assistant: '.($destination->name ?: 'AI'),
            IvrDestinationType::AI_LOAD_BALANCER => "AI Load Balancer: {$destination->name}",
            IvrDestinationType::BUSINESS_HOURS => "Business Hours: {$destination->name}",
        };
    }
}
