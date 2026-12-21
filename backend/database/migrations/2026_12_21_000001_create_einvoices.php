<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El Fatoora (Tunisie TradeNet) e-invoices.
 *
 *  - einvoices: one row per invoice or avoir, with its TEIF XML, the signed
 *    XML and what TTN answered (reference, QR code, rejection reasons).
 *  - company_profiles: which invoices must go through El Fatoora.
 *  - customers: country, and an override of that scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('einvoices', function (Blueprint $t) {
            $t->id();
            $t->string('number', 35)->unique();                       // TEIF DocumentIdentifier
            $t->string('document_type', 12);                          // invoice | credit_note
            $t->foreignId('invoice_id')->nullable()->unique()->constrained('invoices')->cascadeOnDelete();
            $t->foreignId('credit_note_id')->nullable()->unique()->constrained('credit_notes')->cascadeOnDelete();
            $t->string('status', 10)->default('draft');               // draft | signed | sent | accepted | rejected
            $t->longText('xml');
            $t->longText('signed_xml')->nullable();
            $t->string('signer', 200)->nullable();
            $t->string('ttn_id', 40)->nullable();                     // idSaveEfact
            $t->string('ttn_reference', 70)->nullable();
            $t->text('ttn_qr')->nullable();                           // ReferenceCEV, base64 PNG
            $t->text('ttn_message')->nullable();
            $t->json('errors')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamp('accepted_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index('status');
        });

        Schema::table('company_profiles', function (Blueprint $t) {
            $t->string('einvoice_scope', 10)->default('off');         // off | selected | business | all
            $t->date('einvoice_since')->nullable();                   // earlier invoices are left alone
            $t->json('einvoice_category_ids')->nullable();            // only invoices selling these product categories
        });
        Schema::table('customers', function (Blueprint $t) {
            $t->string('country', 2)->default('TN');
            $t->string('einvoice_mode', 10)->default('auto');         // auto | always | never
        });
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['country', 'einvoice_mode']));
        Schema::table('company_profiles', fn (Blueprint $t) => $t->dropColumn(['einvoice_scope', 'einvoice_since', 'einvoice_category_ids']));
        Schema::dropIfExists('einvoices');
    }
};
