<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sendings', function (Blueprint $table): void {
            $table->boolean('requiresMarketingConsent')->default(false);
        });

        DB::update(<<<'SQL'
            UPDATE sendings AS s
            SET "requiresMarketingConsent" = true
            FROM messages AS m
            LEFT JOIN scenarios AS scenario ON scenario.uuid = m.scenario_id
            WHERE s.message = m.id AND (m.type = 2 OR (m.status = 0 AND scenario."messageType" = 2))
            SQL);
    }

    public function down(): void
    {
        Schema::table('sendings', function (Blueprint $table): void {
            $table->dropColumn('requiresMarketingConsent');
        });
    }
};
