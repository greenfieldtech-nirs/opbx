<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

#[ScopedBy([OrganizationScope::class])]
class CallOrigination extends Model
{
    use HasFactory;

    protected $fillable = [
        'organization_id',
        'api_key_id',
        'origin_type',
        'destination_type',
        'origin',
        'destination',
        'status',
        'outcome',
        'call_cap_seconds',
        'session_token',
        'answered_at',
        'ended_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $call): void {
            $call->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'origin_type' => CallOriginationPartyType::class,
            'destination_type' => CallOriginationPartyType::class,
            'status' => CallOriginationStatus::class,
            'outcome' => CallOriginationOutcome::class,
            'call_cap_seconds' => 'integer',
            'answered_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
