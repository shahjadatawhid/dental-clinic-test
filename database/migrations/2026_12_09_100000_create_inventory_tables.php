<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Supplies the clinic keeps (M12): gloves, materials, anaesthetic… Switched off,
        // never deleted. qty_on_hand is a cached total of the item's stock movements.
        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 30)->nullable()->unique();
            $table->string('name', 150)->unique();
            $table->string('category', 20);                    // App\Enums\InventoryCategory
            $table->string('unit', 20);                        // box, piece, ml, pack…
            $table->decimal('reorder_level', 12, 2)->default(0);
            $table->boolean('track_expiry')->default(false);
            $table->decimal('qty_on_hand', 12, 2)->default(0); // cached Σ movements
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->userstamps();
            $table->timestamps();
        });

        // Stock as it came in: one batch per delivery (batch no., expiry). Used oldest
        // expiry first (M12-02). qty_on_hand is the cached Σ of the batch's movements.
        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->string('batch_no', 50)->nullable();
            $table->date('expiry_on')->nullable();
            $table->date('received_on');
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->decimal('qty_on_hand', 12, 2)->default(0);
            $table->timestamps();

            $table->index(['inventory_item_id', 'expiry_on']);
        });

        // Every change in stock, never edited or deleted: the source of truth.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('type', 10);                        // App\Enums\StockMovementType
            $table->decimal('qty', 12, 2);                     // + in, − out
            $table->decimal('balance_after', 12, 2);           // the item's stock after this move
            $table->string('reason', 255)->nullable();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('purchase_id')->nullable(); // FK added with purchases (M12-03)
            $table->foreignId('moved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moved_at');
            $table->timestamps();

            $table->index(['inventory_item_id', 'moved_at']);
            $table->index(['type', 'moved_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_batches');
        Schema::dropIfExists('inventory_items');
    }
};
