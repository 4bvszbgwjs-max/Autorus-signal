<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = ['eventlog_event_trgm_idx' => 'event', 'eventlog_initiator_trgm_idx' => 'initiator'];

    public function up(): void
    {
        $schema = DB::scalar(<<<'SQL'
            SELECT quote_ident(n.nspname)
            FROM pg_extension AS e JOIN pg_namespace AS n ON n.oid = e.extnamespace
            WHERE e.extname = 'pg_trgm'
            SQL);
        foreach (self::INDEXES as $index => $column) {
            $valid = DB::scalar('SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass(?)', ['public.'.$index]);
            if ($valid === false) {
                DB::statement("DROP INDEX CONCURRENTLY public.$index");
            }
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS $index ON public.eventlog USING gin ($column $schema.gin_trgm_ops)");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $index) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS public.$index");
        }
    }
};
