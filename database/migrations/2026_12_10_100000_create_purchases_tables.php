<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Purchases from suppliers (M12-03): one purchase per supplier bill, its lines received into
 * stock batches, and the payment voucher that pays it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->string('purchase_no', 30)->unique();
            $table->foreignId('payee_id')->constrained('payees');
            $table->string('supplier_bill_no', 50)->nullable();
            $table->date('purchased_on');
            $table->decimal('total', 12, 2);
            $table->foreignId('payment_voucher_id')->nullable()->constrained('payment_vouchers');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['payee_id', 'purchased_on']);
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases');
            $table->foreignId('inventory_item_id')->constrained('inventory_items');
            $table->foreignId('stock_batch_id')->nullable()->constrained('stock_batches');
            $table->decimal('qty', 10, 2);
            $table->decimal('unit_cost', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->string('batch_no', 50)->nullable();
            $table->date('expiry_on')->nullable();
            $table->timestamps();
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreign('purchase_id')->references('id')->on('purchases');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropForeign(['purchase_id']);
        });
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
    }
};
