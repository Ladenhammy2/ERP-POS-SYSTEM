<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('label_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_continuous')->default(false);   // thermal roll vs sheet
            $table->decimal('width', 8, 4);                     // sticker size, inches
            $table->decimal('height', 8, 4);
            $table->decimal('paper_width', 8, 4)->nullable();   // null on continuous rolls
            $table->decimal('paper_height', 8, 4)->nullable();
            $table->decimal('top_margin', 8, 4)->default(0);
            $table->decimal('left_margin', 8, 4)->default(0);
            $table->decimal('row_distance', 8, 4)->default(0);  // vertical gap between stickers
            $table->decimal('col_distance', 8, 4)->default(0);  // horizontal gap between stickers
            $table->unsignedTinyInteger('stickers_in_one_row')->default(1);
            $table->string('barcode_type', 20)->default('CODE128'); // CODE128|EAN13|UPCA|CODE39
            $table->boolean('is_default')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('label_settings');
    }
};
