<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each product can carry its own TVA rate (19, 13, 7 or 0 % in Tunisia). Empty
 * means the company's default rate. Lines that give no rate take this one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->decimal('tax_rate', 5, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('tax_rate'));
    }
};
