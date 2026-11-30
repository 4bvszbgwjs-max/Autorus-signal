<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        // A previous interrupted concurrent build can leave an invalid index.
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS admin_audit_retention_idx');
        DB::statement('CREATE INDEX CONCURRENTLY admin_audit_retention_idx ON admin_audit (occurred_at, id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS admin_audit_retention_idx');
    }
};
