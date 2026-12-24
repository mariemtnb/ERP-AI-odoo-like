<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash payments from 5 000 TND.
 *
 *  - company: the limit, the fine on expenses paid in cash (20 %, at least
 *    2 000 TND) and the penalty on cash received without identifying the
 *    client (8 %) — all settings
 *  - payments and POS orders: identity of the person paying in cash (CIN,
 *    passport…) when the customer record has none
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_profiles', function (Blueprint $t) {
            $t->decimal('cash_limit', 14, 3)->default(5000);
            $t->decimal('cash_fine_rate', 5, 2)->default(20);
            $t->decimal('cash_fine_minimum', 14, 3)->default(2000);
            $t->decimal('cash_identity_penalty_rate', 5, 2)->default(8);
        });
        foreach (['payments', 'pos_orders'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('payer_name', 120)->default('');
                $t->string('payer_identity', 40)->default('');
                $t->boolean('identity_override')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['payments', 'pos_orders'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['payer_name', 'payer_identity', 'identity_override']));
        }
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn(['cash_limit', 'cash_fine_rate', 'cash_fine_minimum', 'cash_identity_penalty_rate']));
    }
};
