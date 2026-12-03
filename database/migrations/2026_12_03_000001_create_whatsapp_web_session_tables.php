<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_web_devices')) {
            Schema::create('whatsapp_web_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('device_uid', 64)->unique();
                $table->string('device_name', 120);
                $table->string('token_hash', 64)->unique();
                $table->string('last_status', 32)->default('UNKNOWN')->index();
                $table->dateTime('last_verified_at')->nullable();
                $table->dateTime('last_seen_at')->nullable();
                $table->dateTime('expires_at')->nullable();
                $table->boolean('is_primary')->default(false);
                $table->boolean('is_active')->default(true);
                $table->dateTime('revoked_at')->nullable();
                $table->string('last_ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamps();

                $table->index(['user_id', 'is_active']);
            });
        }

        if (!Schema::hasTable('whatsapp_web_verification_challenges')) {
            Schema::create('whatsapp_web_verification_challenges', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('whatsapp_web_devices')->cascadeOnDelete();
                $table->string('nonce', 64)->unique();
                $table->string('status', 24)->default('pending')->index();
                $table->string('reported_status', 32)->nullable();
                $table->string('reason', 255)->nullable();
                $table->dateTime('requested_at');
                $table->dateTime('responded_at')->nullable();
                $table->dateTime('expires_at')->index();
                $table->timestamps();

                $table->index(['device_id', 'status']);
            });
        }

        if (!Schema::hasTable('whatsapp_web_session_logs')) {
            Schema::create('whatsapp_web_session_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('device_id')->nullable()->constrained('whatsapp_web_devices')->nullOnDelete();
                $table->string('event_type', 50)->index();
                $table->string('session_status', 32)->nullable();
                $table->string('recipient_phone', 32)->nullable();
                $table->boolean('allowed')->default(false);
                $table->string('reason', 255)->nullable();
                $table->json('context')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('whatsapp_processed_webhooks')) {
            Schema::create('whatsapp_processed_webhooks', function (Blueprint $table) {
                $table->id();
                $table->string('wamid', 191)->unique();
                $table->string('phone_number', 32)->nullable();
                $table->dateTime('processed_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_processed_webhooks');
        Schema::dropIfExists('whatsapp_web_session_logs');
        Schema::dropIfExists('whatsapp_web_verification_challenges');
        Schema::dropIfExists('whatsapp_web_devices');
    }
};
