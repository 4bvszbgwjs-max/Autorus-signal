<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_sending_requests', function (Blueprint $table): void {
            $table->char('key_hash', 64)->primary();
            $table->char('request_hash', 64);
            $table->foreignId('sending_id')->nullable()->constrained('sendings')->nullOnDelete();
            $table->index('sending_id');
        });
    }

    public function down(): void
    {
        Schema::drop('manual_sending_requests');
    }
};
