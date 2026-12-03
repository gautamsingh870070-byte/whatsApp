<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('name');
            $table->string('project_key', 64)->unique();
            $table->string('api_secret', 80);
            $table->string('allowed_domain');
            $table->string('whatsapp_number', 25)->nullable();
            $table->string('icon_color', 20)->default('#25D366');
            $table->string('button_position', 10)->default('right');
            $table->string('button_text', 100)->default('Chat with us');
            $table->string('welcome_message', 500)->default('Hello! How can we help you today?');
            $table->json('allowed_templates')->nullable();
            $table->boolean('allow_custom_message')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_projects');
    }
};

