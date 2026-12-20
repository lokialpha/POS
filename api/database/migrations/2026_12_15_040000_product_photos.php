<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE products ADD COLUMN photo text, ADD COLUMN photo_version uuid,
                ADD CONSTRAINT product_photo_pair CHECK ((photo IS NULL) = (photo_version IS NULL));
            GRANT UPDATE(photo,photo_version) ON products TO app_tenant;

            CREATE OR REPLACE FUNCTION app.protect_catalog() RETURNS trigger LANGUAGE plpgsql
            SECURITY INVOKER SET search_path = pg_catalog AS $$
            BEGIN
                IF current_user <> 'app_tenant' THEN RETURN NEW; END IF;
                IF app.business_role() IN ('cashier','staff','warehouse') THEN
                    IF (NEW.name,NEW.price,NEW.category,NEW.barcode,NEW.photo,NEW.photo_version)
                        IS DISTINCT FROM (OLD.name,OLD.price,OLD.category,OLD.barcode,OLD.photo,OLD.photo_version)
                       OR (app.business_role() <> 'warehouse' AND
                          (app.current_uuid('app.checkout_id') IS NULL OR NEW.stock >= OLD.stock)) THEN
                        RAISE EXCEPTION 'Catalog changes require management access';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
        SQL);
    }

    public function down(): void
    {
        throw new RuntimeException('Apply a forward migration to preserve product photos.');
    }
};
