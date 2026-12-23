<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('server_code', 50);
            $table->string('custom_code', 50)->nullable();
            $table->string('category_group', 120)->nullable();
            $table->string('name', 255);
            $table->bigInteger('cost_price')->default(0);
            $table->bigInteger('sell_price')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'server_code']);
            $table->unique(['user_id', 'custom_code']);
            $table->index(['user_id', 'category_group']);
            $table->index(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
