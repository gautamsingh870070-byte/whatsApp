<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppLog extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_logs';

    protected $fillable = [
        'user_id',
        'project_id',
        'source_domain',
        'phone_number',
        'template_name',
        'message_type',
        'status',
        'api_response',
    ];

    protected $casts = [
        'api_response' => 'array',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(WhatsAppProject::class, 'project_id');
    }
}
