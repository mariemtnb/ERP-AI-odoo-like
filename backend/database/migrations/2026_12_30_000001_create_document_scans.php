<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scanned papers booked in the accounts: the papers themselves, and the
 * expense accounts of the Tunisian chart they go to (re-mappable in Settings).
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        '60611' => 'Électricité et gaz', '60612' => 'Eau', '60613' => 'Carburants', '6063' => 'Petits équipements et outillage',
        '6064' => 'Fournitures administratives', '613' => 'Locations', '615' => 'Entretien et réparations', '616' => "Primes d'assurances",
        '622' => "Rémunérations d'intermédiaires et honoraires", '623' => 'Publicité, publications et relations publiques',
        '624' => 'Transports', '6251' => 'Voyages et déplacements', '6257' => 'Réceptions et restauration',
        '6261' => 'Frais postaux', '6262' => 'Télécommunications',
    ];

    private const MAPPINGS = [
        'expense_electricity_gas' => ['60611', 'Electricity and gas', 'STEG'], 'expense_water' => ['60612', 'Water', 'SONEDE'],
        'expense_fuel' => ['60613', 'Fuel', 'Carburants'], 'expense_small_equipment' => ['6063', 'Small equipment', 'Petit équipement'],
        'expense_office_supplies' => ['6064', 'Office supplies', 'Fournitures de bureau'], 'expense_rent' => ['613', 'Rent', 'Loyers et locations'],
        'expense_maintenance' => ['615', 'Maintenance and repairs', 'Entretien et réparations'], 'expense_insurance' => ['616', 'Insurance', 'Assurances'],
        'expense_fees' => ['622', 'Professional fees', 'Honoraires'], 'expense_advertising' => ['623', 'Advertising', 'Publicité'],
        'expense_transport' => ['624', 'Transport', 'Transports de biens'], 'expense_travel' => ['6251', 'Travel', 'Déplacements'],
        'expense_restaurant' => ['6257', 'Restaurant and receptions', 'Réceptions'], 'expense_postage' => ['6261', 'Postage', 'Frais postaux'],
        'expense_telecom' => ['6262', 'Telecom', 'Téléphone et internet'], 'expense_taxes' => ['66', 'Taxes and stamps', 'Impôts, taxes et timbres'],
        'expense_other' => ['6000', 'Other expenses', 'Autres charges'],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::ACCOUNTS as $code => $name) {
            DB::table('accounts')->insertOrIgnore(['code' => (string) $code, 'name' => $name, 'type' => 'expense', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (self::MAPPINGS as $key => [$code, $label, $description]) {
            DB::table('account_mappings')->insertOrIgnore(['key' => $key, 'account_code' => $code, 'label' => $label, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::table('company_profiles', fn (Blueprint $t) => $t->boolean('scan_auto_post')->default(true));

        Schema::create('document_scans', function (Blueprint $t) {
            $t->id();
            $t->string('status', 12)->default('reading'); // reading | review | posted
            $t->string('path');
            $t->string('filename');
            $t->string('mime', 60)->default('');
            $t->unsignedInteger('size')->default(0);
            $t->string('sha256', 64)->index();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->text('text')->default('');
            $t->json('reading')->nullable();  // what the model answered, untouched
            $t->json('data')->nullable();     // the paper as the ERP understands it (or as corrected)
            $t->json('issues')->nullable();   // why it waits for someone
            $t->string('note', 300)->default('');
            $t->boolean('auto_posted')->default(false);
            $t->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('vendor_bill_id')->nullable()->constrained()->nullOnDelete();
            $t->boolean('created_bill')->default(false);
            $t->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('posted_at')->nullable();
            $t->timestamps();
            $t->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_scans');
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn('scan_auto_post'));
        DB::table('account_mappings')->whereIn('key', array_keys(self::MAPPINGS))->delete();
        // The accounts stay: entries may use them.
    }
};
