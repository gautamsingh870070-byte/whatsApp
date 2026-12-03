<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('user_id')->constrained('whatsapp_projects')->nullOnDelete();
            $table->string('source_domain')->nullable()->after('project_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
            $table->dropColumn('source_domain');
        });
    }
};

