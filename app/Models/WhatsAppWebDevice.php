<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppWebDevice extends Model
{
    use HasFactory;

    public const STATUS_NOT_OPEN = 'NOT_OPEN';
    public const STATUS_NOT_LOGGED_IN = 'NOT_LOGGED_IN';
    public const STATUS_CONNECTING = 'CONNECTING';
    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DISCONNECTED = 'DISCONNECTED';
    public const STATUS_UNKNOWN = 'UNKNOWN';

    public const VALID_STATUSES = [
        self::STATUS_NOT_OPEN,
        self::STATUS_NOT_LOGGED_IN,
        self::STATUS_CONNECTING,
        self::STATUS_ACTIVE,
        self::STATUS_DISCONNECTED,
        self::STATUS_UNKNOWN,
    ];

    protected $table = 'whatsapp_web_devices';

    protected $fillable = [
        'user_id',
        'device_uid',
        'device_name',
        'token_hash',
        'last_status',
        'last_verified_at',
        'last_seen_at',
        'expires_at',
        'is_primary',
        'is_active',
        'revoked_at',
        'last_ip',
        'user_agent',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'last_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'is_primary' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function challenges(): HasMany
    {
        return $this->hasMany(WhatsAppWebChallenge::class, 'device_id');
    }

    public function sessionLogs(): HasMany
    {
        return $this->hasMany(WhatsAppWebSessionLog::class, 'device_id');
    }

    public function isRevoked(): bool
    {
        return !$this->is_active || $this->revoked_at !== null;
    }

    public function isOnline(int $maxAgeSeconds = 25): bool
    {
        if ($this->isRevoked() || !$this->last_seen_at) {
            return false;
        }

        return $this->last_seen_at->greaterThanOrEqualTo(now()->subSeconds($maxAgeSeconds));
    }

    public function isFreshlyActive(): bool
    {
        if ($this->isRevoked() || $this->last_status !== self::STATUS_ACTIVE) {
            return false;
        }

        return $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
