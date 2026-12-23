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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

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
        'call_cap_seconds',
    ];

    // Server-owned fields (status, outcome, session_token, answered_at, ended_at) are not
    // fillable: the state machine sets them through guarded updates.

    protected $hidden = ['session_token'];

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

    /**
     * The call's row of the origination matrix: M1 extension to inside, M2 extension to external,
     * M3 external to inside, M4 external to external. "Inside" is an extension or an own DID.
     */
    public static function matrixRowFor(bool $extensionOrigin, bool $insideDestination): string
    {
        return 'M'.(($extensionOrigin ? 0 : 2) + ($insideDestination ? 1 : 2));
    }

    /** The request attribute the connect sets for the first Dial; VoiceRoutingManager reads it. */
    public const CATEGORY_ATTRIBUTE = 'origination_category';

    /** The recording mode the call follows (D-3): an extension origin is internal, an outside origin is outbound. */
    public function recordingCategory(): string
    {
        return $this->origin_type === CallOriginationPartyType::EXTENSION ? 'internal' : 'outbound';
    }

    public function matrixRow(): string
    {
        return self::matrixRowFor(
            $this->origin_type === CallOriginationPartyType::EXTENSION,
            $this->destination_type !== CallOriginationPartyType::EXTERNAL,
        );
    }

    /** A log fault must never change the API answer or the call: it goes to report() (the exception handler's own sinks). */
    public static function logSafely(string $level, string $message, array $context): void
    {
        try {
            Log::{$level}($message, $context);
        } catch (Throwable $e) {
            report($e);
        }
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
