<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase order or goods receipt is opened as a server-side draft the
 * moment it is started: it takes its document number straight away and is
 * autosaved until it is posted. A draft's entries live in draft_payload;
 * posting writes them into the real header and line tables.
 *
 * Purchase orders use is_draft (an unposted draft is still DRAFT in status,
 * so the flag keeps every existing order exactly as it was). Goods receipts
 * already carry DRAFT/POSTED in status and use that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->boolean('is_draft')->default(false)->after('status');
            $table->json('draft_payload')->nullable()->after('is_draft');
            $table->unsignedInteger('draft_revision')->default(0)->after('draft_payload');
            // A draft has no supplier until one is chosen.
            $table->uuid('supplier_id')->nullable()->change();
        });

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->json('draft_payload')->nullable()->after('status');
            $table->unsignedInteger('draft_revision')->default(0)->after('draft_payload');
            $table->uuid('supplier_id')->nullable()->change();
            $table->uuid('store_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropColumn(['draft_payload', 'draft_revision']);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn(['is_draft', 'draft_payload', 'draft_revision']);
        });
    }
};
