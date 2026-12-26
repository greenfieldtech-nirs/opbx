<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VoicemailStatus;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ScopedBy([OrganizationScope::class])]
class VoicemailMessage extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'extension_id',
        'left_for_user_id',
        'caller_number',
        'session_token',
        'status',
        'source_url',
        'storage_path',
        'mime_type',
        'duration_seconds',
        'email_attempts',
        'heard_at',
        'email_settled_at',
    ];

    // The recording address opens without a key, so it is treated as a secret (SR-40).
    protected $hidden = ['source_url'];

    protected function casts(): array
    {
        return [
            'status' => VoicemailStatus::class,
            'duration_seconds' => 'integer',
            'email_attempts' => 'integer',
            'heard_at' => 'datetime',
            'email_settled_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }
}
