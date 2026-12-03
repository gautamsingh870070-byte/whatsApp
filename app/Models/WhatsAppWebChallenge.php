<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppWebChallenge extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_web_verification_challenges';

    protected $fillable = [
        'device_id',
        'nonce',
        'status',
        'reported_status',
        'reason',
        'requested_at',
        'responded_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'responded_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppWebDevice::class, 'device_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
