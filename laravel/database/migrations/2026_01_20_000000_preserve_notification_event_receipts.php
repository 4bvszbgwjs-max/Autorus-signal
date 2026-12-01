<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_event_receipts', function (Blueprint $table): void {
            $table->char('event_key', 64)->primary();
        });

        DB::unprepared(<<<'SQL'
            LOCK TABLE messages IN SHARE ROW EXCLUSIVE MODE;

            INSERT INTO notification_event_receipts (event_key)
            SELECT encode(sha256(convert_to("eventId", 'UTF8')), 'hex')
            FROM messages
            ON CONFLICT DO NOTHING;

            CREATE FUNCTION signal_record_notification_event() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    INSERT INTO notification_event_receipts (event_key)
                    VALUES (encode(sha256(convert_to(NEW."eventId", 'UTF8')), 'hex'))
                    ON CONFLICT DO NOTHING;
                ELSIF NEW."eventId" IS DISTINCT FROM OLD."eventId" THEN
                    INSERT INTO notification_event_receipts (event_key)
                    VALUES (encode(sha256(convert_to(NEW."eventId", 'UTF8')), 'hex'));
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER signal_record_notification_event
                AFTER INSERT OR UPDATE OF "eventId" ON messages
                FOR EACH ROW EXECUTE FUNCTION signal_record_notification_event();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER signal_record_notification_event ON messages;
            DROP FUNCTION signal_record_notification_event();
            SQL);
        Schema::dropIfExists('notification_event_receipts');
    }
};
