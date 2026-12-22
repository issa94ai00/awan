<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A change log of the public catalogue, for delta sync in the mobile app.
 *
 * Triggers on `products` and `product_variants` write one row per change, so
 * every write is captured: Eloquent saves, raw queries, stock movements and
 * seeders alike. A variant change is recorded against its product, because the
 * app re-fetches whole products. The row id is the revision the app stores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_revisions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('op', 8); // upsert | delete
            $table->timestamp('created_at')->useCurrent();
            $table->index('product_id');
        });

        if (! in_array(DB::getDriverName(), ['mysql', 'sqlite'], true)) {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_products_after_insert AFTER INSERT ON products FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (NEW.id, 'upsert', CURRENT_TIMESTAMP);
END
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_products_after_update AFTER UPDATE ON products FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (NEW.id, 'upsert', CURRENT_TIMESTAMP);
END
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_products_after_delete AFTER DELETE ON products FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (OLD.id, 'delete', CURRENT_TIMESTAMP);
END
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_variants_after_insert AFTER INSERT ON product_variants FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (NEW.product_id, 'upsert', CURRENT_TIMESTAMP);
END
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_variants_after_update AFTER UPDATE ON product_variants FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (NEW.product_id, 'upsert', CURRENT_TIMESTAMP);
END
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER catalog_variants_after_delete AFTER DELETE ON product_variants FOR EACH ROW
BEGIN
  INSERT INTO catalog_revisions (product_id, op, created_at) VALUES (OLD.product_id, 'upsert', CURRENT_TIMESTAMP);
END
SQL);
    }

    public function down(): void
    {
        foreach ([
            'catalog_products_after_insert', 'catalog_products_after_update', 'catalog_products_after_delete',
            'catalog_variants_after_insert', 'catalog_variants_after_update', 'catalog_variants_after_delete',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
        Schema::dropIfExists('catalog_revisions');
    }
};
