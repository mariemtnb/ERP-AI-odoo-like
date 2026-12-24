<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customers accept and sign, or refuse, a quote on their portal link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->date('quote_valid_until')->nullable());
        Schema::table('company_profiles', function (Blueprint $t) {
            $t->unsignedSmallInteger('quote_validity_days')->default(30);
            $t->boolean('quote_auto_confirm')->default(false);
        });

        Schema::create('quote_responses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $t->string('decision', 10);               // accepted | refused
            $t->string('signer_name', 150)->default('');
            $t->string('signer_role', 100)->default('');
            $t->string('reason', 1000)->default('');  // refusals
            $t->decimal('total_amount', 14, 3);
            $t->string('content_hash', 64);           // what was on screen
            $t->string('pdf_path')->nullable();       // the signed copy, frozen
            $t->string('pdf_sha256', 64)->nullable();
            $t->string('ip', 45)->default('');
            $t->string('user_agent', 300)->default('');
            $t->timestamp('superseded_at')->nullable(); // a refusal reopened by staff
            $t->timestamps();
            $t->index(['sale_id', 'superseded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_responses');
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn(['quote_validity_days', 'quote_auto_confirm']));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('quote_valid_until'));
    }
};
