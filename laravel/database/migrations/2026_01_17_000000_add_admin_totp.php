<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_accounts', function (Blueprint $table): void {
            $table->text('totp_secret')->nullable();
            $table->unsignedBigInteger('totp_last_step')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admin_accounts', fn (Blueprint $table) => $table->dropColumn(['totp_secret', 'totp_last_step']));
    }
};
