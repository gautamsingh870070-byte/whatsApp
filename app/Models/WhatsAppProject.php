<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Whatsapp\WhatsappSdk\Services\ProjectService;

class WhatsAppProject extends Model
{
    use HasFactory;

    protected $table = 'whatsapp_projects';

    protected $fillable = [
        'user_id',
        'name',
        'project_key',
        'api_secret',
        'allowed_domain',
        'whatsapp_number',
        'icon_color',
        'button_position',
        'button_text',
        'welcome_message',
        'allowed_templates',
        'allow_custom_message',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'allowed_templates' => 'array',
            'allow_custom_message' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WhatsAppLog::class, 'project_id');
    }

    /**
     * Normalize a website URL or hostname into a lowercase domain (e.g. panditjiapp.com).
     */
    public static function normalizeDomain(string $urlOrDomain): string
    {
        return ProjectService::normalizeDomain($urlOrDomain);
    }

    /**
     * Check whether an incoming Origin or Referer URL matches this project's allowed domain.
     */
    public function isDomainAllowed(?string $originOrReferer): bool
    {
        return ProjectService::isDomainMatch($this->allowed_domain, $originOrReferer);
    }

    /**
     * Check whether a Meta template name is permitted for this project.
     */
    public function isTemplateAllowed(string $templateName): bool
    {
        return in_array($templateName, $this->allowed_templates ?? [], true);
    }
}

