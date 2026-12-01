<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_opt_out_addresses', function (Blueprint $table): void {
            $table->string('field', 32);
            $table->char('address_key', 64);
            $table->primary(['field', 'address_key']);
        });

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION signal_marketing_address_key(field text, address text)
            RETURNS text LANGUAGE sql IMMUTABLE STRICT AS $$
                SELECT encode(sha256(convert_to(
                    CASE
                        WHEN field = 'email' THEN lower(btrim(address))
                        WHEN field = 'telegramChatId' THEN lower(address)
                        WHEN field = 'phone' AND btrim(address) ~ '^[+]?[0-9][0-9 .()-]*$'
                            THEN regexp_replace(address, '[^0-9]', '', 'g')
                        ELSE address
                    END, 'UTF8')), 'hex')
            $$;

            CREATE FUNCTION signal_recipient_opt_out_keys(recipient recipients)
            RETURNS TABLE (field text, address_key text) LANGUAGE sql IMMUTABLE STRICT AS $$
                SELECT address.field, signal_marketing_address_key(address.field, address.value)
                FROM (VALUES
                    ('phone', recipient.phone),
                    ('email', recipient.email),
                    ('applicationFirebaseToken', recipient."applicationFirebaseToken"),
                    ('telegramChatId', recipient."telegramChatId")
                ) AS address(field, value)
                WHERE btrim(address.value) <> ''
            $$;

            CREATE FUNCTION signal_remember_recipient_opt_out()
            RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO marketing_opt_out_addresses (field, address_key)
                SELECT field, address_key FROM signal_recipient_opt_out_keys(NEW)
                ORDER BY field, address_key
                ON CONFLICT DO NOTHING;
                RETURN NULL;
            END
            $$;

            CREATE TRIGGER signal_remember_recipient_opt_out
            AFTER INSERT OR UPDATE OF "isSubscribe", phone, email, "telegramChatId", "applicationFirebaseToken"
            ON recipients FOR EACH ROW WHEN (NEW."isSubscribe" IS FALSE)
            EXECUTE FUNCTION signal_remember_recipient_opt_out();

            INSERT INTO marketing_opt_out_addresses (field, address_key)
            SELECT DISTINCT keys.field, keys.address_key
            FROM recipients AS recipient
            CROSS JOIN LATERAL signal_recipient_opt_out_keys(recipient) AS keys
            WHERE recipient."isSubscribe" IS FALSE
            ON CONFLICT DO NOTHING;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER signal_remember_recipient_opt_out ON recipients;
            DROP FUNCTION signal_remember_recipient_opt_out();
            DROP FUNCTION signal_recipient_opt_out_keys(recipients);
            DROP FUNCTION signal_marketing_address_key(text, text);
            SQL);
        Schema::drop('marketing_opt_out_addresses');
    }
};
