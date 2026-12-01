<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('metrics_snapshot', function (Blueprint $table): void {
            $table->string('name', 32)->primary();
            $table->jsonb('counts');
            $table->timestampTz('collected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metrics_snapshot');
    }
};
