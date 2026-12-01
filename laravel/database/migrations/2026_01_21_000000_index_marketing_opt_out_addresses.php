<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'recipients_optout_email_idx' => '(lower(btrim(email)))',
        'recipients_optout_telegram_idx' => '(lower("telegramChatId"))',
        'recipients_optout_phone_idx' => "((CASE WHEN btrim(phone) ~ '^[+]?[0-9][0-9 .()-]*$' THEN regexp_replace(phone, '[^0-9]', '', 'g') ELSE phone END))",
        'recipients_optout_firebase_idx' => '("applicationFirebaseToken")',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS $name");
            DB::statement("CREATE INDEX CONCURRENTLY $name ON recipients $columns WHERE \"isSubscribe\" = false");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS $name");
        }
    }
};
