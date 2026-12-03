<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PPB traceability: the batch and expiry keyed from the physical product are
 * checked against the supplier's delivery note and invoice. Rows that predate
 * the check keep a null verification_status ("not checked").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->string('delivery_note_number', 100)->nullable()->after('doc_number');
            $table->string('verification_status', 20)->nullable()->after('status');
        });

        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            $table->string('dn_batch_number', 100)->nullable()->after('batch_number');
            $table->date('dn_expiry_date')->nullable()->after('dn_batch_number');
            $table->string('inv_batch_number', 100)->nullable()->after('dn_expiry_date');
            $table->date('inv_expiry_date')->nullable()->after('inv_batch_number');
            $table->string('verification_status', 20)->nullable()->after('inv_expiry_date');
            $table->json('verification_findings')->nullable()->after('verification_status');
            $table->text('verification_override_reason')->nullable()->after('verification_findings');
            $table->unsignedBigInteger('verification_override_by')->nullable()->after('verification_override_reason');
            $table->timestamp('verification_override_at')->nullable()->after('verification_override_by');
        });

        Schema::table('product_batches', function (Blueprint $table) {
            $table->string('verification_status', 20)->nullable()->after('status');
        });

        Schema::table('supplier_invoice_lines', function (Blueprint $table) {
            $table->string('batch_number', 100)->nullable()->after('product_id');
            $table->date('expiry_date')->nullable()->after('batch_number');
            $table->string('verification_status', 20)->nullable()->after('expiry_date');
            $table->json('verification_findings')->nullable()->after('verification_status');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoice_lines', function (Blueprint $table) {
            $table->dropColumn(['batch_number', 'expiry_date', 'verification_status', 'verification_findings']);
        });
        Schema::table('product_batches', fn (Blueprint $table) => $table->dropColumn('verification_status'));
        Schema::table('goods_receipt_lines', function (Blueprint $table) {
            $table->dropColumn(['dn_batch_number', 'dn_expiry_date', 'inv_batch_number', 'inv_expiry_date', 'verification_status', 'verification_findings', 'verification_override_reason', 'verification_override_by', 'verification_override_at']);
        });
        Schema::table('goods_receipts', fn (Blueprint $table) => $table->dropColumn(['delivery_note_number', 'verification_status']));
    }
};
