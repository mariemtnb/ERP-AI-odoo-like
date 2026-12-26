<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            // What to fill in for the products of this category: [{name, type: text|number|choice, unit, options}].
            $table->jsonb('spec_fields')->nullable();
            $table->decimal('default_margin', 7, 2)->nullable();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->jsonb('specs')->nullable();
            // Transport, packaging… per piece: used to work out the selling price only.
            $table->decimal('extra_cost', 14, 3)->default(0);
            $table->string('image_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['specs', 'extra_cost', 'image_path']));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn(['spec_fields', 'default_margin']));
    }
};
