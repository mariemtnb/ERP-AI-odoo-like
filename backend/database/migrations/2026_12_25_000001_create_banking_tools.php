<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Banking tools: saved statement mapping, print positions, transfer file format, bordereaux de remise. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_accounts', function (Blueprint $table) {
            $table->json('statement_mapping')->nullable();
            $table->json('print_layouts')->nullable();
            $table->json('transfer_format')->nullable();
        });

        Schema::create('bank_remittances', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->string('kind', 10);
            $table->foreignId('bank_account_id')->constrained('bank_accounts');
            $table->date('remittance_date');
            $table->decimal('total', 15, 3)->default(0);
            $table->unsignedInteger('items_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('payment_instruments', function (Blueprint $table) {
            $table->foreignId('remittance_id')->nullable()->constrained('bank_remittances')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_instruments', fn (Blueprint $table) => $table->dropConstrainedForeignId('remittance_id'));
        Schema::dropIfExists('bank_remittances');
        Schema::table('bank_accounts', fn (Blueprint $table) => $table->dropColumn(['statement_mapping', 'print_layouts', 'transfer_format']));
    }
};
