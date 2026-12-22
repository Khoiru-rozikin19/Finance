<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->string('ai_model', 80)->nullable()->after('ai_provider');
            $table->text('ai_api_key')->nullable()->after('ai_model');
            $table->string('gateway_url', 180)->default('http://127.0.0.1:3001')->after('connection_status');
            $table->string('webhook_secret', 100)->nullable()->after('gateway_url');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_settings', function (Blueprint $table) {
            $table->dropColumn(['ai_model', 'ai_api_key', 'gateway_url', 'webhook_secret']);
        });
    }
};
