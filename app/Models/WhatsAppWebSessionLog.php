<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppWebSessionLog extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_web_session_logs';

    protected $fillable = [
        'user_id',
        'device_id',
        'event_type',
        'session_status',
        'recipient_phone',
        'allowed',
        'reason',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'allowed' => 'boolean',
            'context' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppWebDevice::class, 'device_id');
    }
}
