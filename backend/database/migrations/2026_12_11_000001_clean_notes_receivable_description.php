<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The default "notes receivable" mapping was described with a colloquial
 * term ("Effets à recevoir / kembyelet"), visible in Settings → Localization.
 * Use the professional wording. Only the untouched default is changed, so a
 * description a company edited itself is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('account_mappings')
            ->where('key', 'notes_receivable')
            ->where('description', 'Effets à recevoir / kembyelet')
            ->update(['description' => 'Effets à recevoir']);
    }

    public function down(): void
    {
        DB::table('account_mappings')
            ->where('key', 'notes_receivable')
            ->where('description', 'Effets à recevoir')
            ->update(['description' => 'Effets à recevoir / kembyelet']);
    }
};
