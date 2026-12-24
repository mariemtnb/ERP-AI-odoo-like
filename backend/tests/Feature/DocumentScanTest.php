<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\Bank;
use App\Models\CompanyProfile;
use App\Models\DocumentScan;
use App\Models\Payment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Services\Scan\DocumentScanService;
use App\Services\Scan\TextReader;
use App\Services\TaxDeclarationService;
use App\Services\VatService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Any paper scanned: read, booked when it is clear, kept for a person when it is not. */
class DocumentScanTest extends TestCase
{
    use RefreshDatabase;

    private const STEG = "Société Tunisienne de l'Electricité et du Gaz\nSTEG  District Sfax\nFacture N° 2026041877\nRéférence : 551234560\nDate : 12/04/2026\n"
        ."Total H.T 100,000\nTVA 19 % 100,000 19,000\nMontant à payer 119,000\nDate limite de paiement 05/05/2026";

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        Storage::fake('local');
        $this->travelTo('2026-04-25 10:00:00');
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
    }

    private function api(): static
    {
        return $this->actingAs($this->manager, 'api');
    }

    /** What the model would answer for the STEG bill above. */
    private function ai(array $over = []): array
    {
        return $over + ['kind' => 'utility_bill', 'issuer_name' => 'STEG', 'issuer_tax_id' => null, 'document_number' => '2026041877', 'date' => '2026-04-12',
            'due_date' => '2026-05-05', 'currency' => 'TND', 'total' => '119,000', 'net_before_tax' => '100,000',
            'vat' => [['rate' => '19%', 'base' => '100,000', 'amount' => '19,000']], 'stamp_duty' => null, 'paid' => false,
            'payment_method' => null, 'category' => 'electricity_gas', 'summary' => 'Électricité'];
    }

    private function scan(string $text, ?array $ai, string $source = 'ocr'): DocumentScan
    {
        static $n = 0;
        $n++;
        $scan = DocumentScan::create(['path' => "scans/{$n}.png", 'filename' => "{$n}.png", 'sha256' => hash('sha256', (string) $n), 'created_by' => $this->manager->id]);

        return DocumentScanService::interpret($scan, ['text' => $text, 'text_source' => $source, 'ai' => $ai]);
    }

    private function bal(string $code): float
    {
        return round((float) DB::table('journal_entry_lines')->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('accounts.code', $code)->sum(DB::raw('debit - credit')), 3);
    }

    private function april(): array
    {
        return VatService::forPeriod('2026-04-01', '2026-04-30');
    }

    public function test_an_electricity_bill_is_uploaded_read_and_booked_alone(): void
    {
        Http::fake(['*/read-document' => Http::response(['text' => self::STEG, 'text_source' => 'ocr', 'ai' => $this->ai()])]);
        $file = UploadedFile::fake()->createWithContent('steg.pdf', "%PDF-1.4\n%fake");
        $id = $this->api()->post('/api/v1/scans', ['file' => $file])->assertCreated()->assertJsonPath('status', 'reading')->json('id');
        $this->artisan('scans:read')->assertSuccessful();

        $s = $this->api()->getJson("/api/v1/scans/{$id}")->assertOk()->assertJsonPath('status', 'posted')->assertJsonPath('auto_posted', true)
            ->assertJsonPath('supplier_name', 'STEG')->json();
        $this->assertSame([['60611', '100.000'], ['4366', '19.000']], array_map(fn ($l) => [$l['account'], $l['debit']], array_slice($s['entries'][0]['lines'], 0, 2)));
        $bill = VendorBill::first();
        $this->assertSame(['approved', '119.000', '2026041877'], [$bill->status, $bill->total_amount, $bill->supplier_ref]);
        $this->assertSame(-119.0, $this->bal(AccountMap::code('payable')));
        $this->assertEqualsWithDelta(19, $this->april()['input_vat'], 0.001);

        // The same file again is refused at once.
        $this->api()->post('/api/v1/scans', ['file' => UploadedFile::fake()->createWithContent('copy.pdf', "%PDF-1.4\n%fake")])->assertStatus(409);
    }

    public function test_two_readings_that_disagree_wait_for_a_person(): void
    {
        $s = $this->scan(self::STEG, $this->ai(['total' => '191,000']));
        $this->assertSame('review', $s->status);
        $this->assertContains('total_unsure', $s->issues);
        $this->assertSame(0, VendorBill::count());
        $this->assertSame(0, DB::table('journal_entries')->count());

        // Corrected by hand, it is booked.
        $d = ['total' => 119] + $s->data;
        $this->api()->postJson("/api/v1/scans/{$s->id}/book", $d)->assertOk()->assertJsonPath('status', 'posted')->assertJsonPath('auto_posted', false);
        $this->assertSame(100.0, $this->bal('60611'));
        $this->api()->postJson("/api/v1/scans/{$s->id}/book", $d)->assertStatus(409);
    }

    public function test_without_the_model_only_figures_that_add_up_are_booked(): void
    {
        $this->assertSame('posted', $this->scan(self::STEG, null)->status);

        // One digit misread: 119 is not 100 + 16.
        $bad = $this->scan(str_replace(['19,000', '2026041877'], ['16,000', '2026041878'], str_replace('119,000', '118,000', self::STEG)), null);
        $this->assertSame('review', $bad->status);
        $this->assertContains('total_unsure', $bad->issues);

        // Nothing read at all.
        $none = $this->scan('', null);
        $this->assertSame(['unreadable'], $none->issues);
    }

    public function test_the_same_bill_is_not_booked_twice(): void
    {
        $this->scan(self::STEG, $this->ai());
        $again = $this->scan(self::STEG, $this->ai());
        $this->assertSame(['review', ['duplicate']], [$again->status, $again->issues]);
        $this->api()->postJson("/api/v1/scans/{$again->id}/book", $again->data)->assertStatus(409);
        $this->assertSame(1, VendorBill::count());

        // Next month's bill of the same amount, other number and date: a new bill.
        $this->travelTo('2026-05-20 10:00:00');
        $may = $this->scan(str_replace(['2026041877', '12/04/2026', '05/05/2026'], ['2026051877', '12/05/2026', '05/06/2026'], self::STEG),
            $this->ai(['document_number' => '2026051877', 'date' => '2026-05-12']));
        $this->assertSame('posted', $may->status);
    }

    public function test_a_receipt_pays_the_bill_already_booked(): void
    {
        $bill = $this->scan(self::STEG, $this->ai())->vendorBill;
        $receipt = $this->scan("STEG\nQuittance N° 99887\nDate 20/04/2026\nReçu la somme de 119,000 DT\nEspèces",
            $this->ai(['kind' => 'receipt', 'document_number' => '99887', 'date' => '2026-04-20', 'vat' => [], 'net_before_tax' => null, 'paid' => true, 'payment_method' => 'cash']));

        $this->assertSame(['posted', []], [$receipt->status, $receipt->issues]);
        $this->assertSame($bill->id, $receipt->vendor_bill_id);
        $this->assertSame('paid', $bill->refresh()->status);
        $this->assertSame(1, VendorBill::count());
        $this->assertSame(0.0, $this->bal(AccountMap::code('payable')));
        $this->assertSame(-119.0, $this->bal(AccountMap::code('cash')));
        $this->assertSame(100.0, $this->bal('60611'), 'the expense is counted once');

        // Undone: the bill is owed again, the cash is back.
        $this->api()->postJson("/api/v1/scans/{$receipt->id}/undo")->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame('approved', $bill->refresh()->status);
        $this->assertSame(0.0, $this->bal(AccountMap::code('cash')));
        $this->assertSame(0, Payment::count());
    }

    public function test_a_shop_ticket_paid_by_card_goes_through_the_bank(): void
    {
        $bank = BankAccount::create(['bank_id' => Bank::where('code', 'BIAT')->value('id'), 'label' => 'CC', 'currency' => 'TND', 'current_balance' => 500]);
        $text = "PAPETERIE EL MANAR\nMF 1234567/A/M/000\nTicket N° 000452\nLe 18/04/2026\nRamette A4 24,500\nTOTAL TTC 24,500\nCarte bancaire";
        $s = $this->scan($text, $this->ai(['kind' => 'till_ticket', 'issuer_name' => 'Papeterie El Manar', 'issuer_tax_id' => '1234567/A/M/000', 'document_number' => '000452',
            'date' => '2026-04-18', 'due_date' => null, 'total' => '24,500', 'net_before_tax' => null, 'vat' => [], 'paid' => true, 'payment_method' => 'card', 'category' => 'office_supplies']));

        $this->assertSame(['posted', []], [$s->status, $s->issues]);
        $this->assertSame(24.5, $this->bal('6064'));
        $this->assertSame('paid', $s->vendorBill->status);
        $this->assertSame(475.5, (float) $bank->refresh()->current_balance);
        $this->assertSame('1234567/A/M/000', Supplier::first()->tax_id);
        $this->assertSame(0.0, (float) $this->april()['input_vat']);

        $this->api()->postJson("/api/v1/scans/{$s->id}/undo")->assertOk();
        $this->assertSame(500.0, (float) $bank->refresh()->current_balance);
        $this->assertSame([0.0, 0.0], [$this->bal('6064'), $this->bal(AccountMap::code('payable'))]);
        $this->assertSame('cancelled', VendorBill::first()->status);
        // Taken out of the books, it can be booked again.
        $this->api()->postJson("/api/v1/scans/{$s->id}/book", $s->data)->assertOk();
    }

    public function test_the_invoice_of_received_goods_is_matched_not_counted_twice(): void
    {
        $supplier = Supplier::create(['name' => 'Farine du Sud']);
        $product = Product::create(['sku' => 'F1', 'name' => 'Farine', 'price' => 20, 'cost' => 11.9]);
        $po = PurchaseOrder::create(['number' => 'PO-1', 'supplier_id' => $supplier->id, 'order_date' => '2026-04-01', 'status' => PurchaseOrder::STATUS_RECEIVED, 'received_date' => '2026-04-05', 'created_by' => $this->manager->id]);
        $po->lines()->create(['product_id' => $product->id, 'quantity' => 10, 'received_qty' => 10, 'unit_price' => 11.9, 'tax_rate' => 19]);

        $text = "FARINE DU SUD\nFacture N° F-778\nDate 06/04/2026\nTotal HT 100,000\nTVA 19 % 19,000\nTimbre 1,000\nTotal TTC 120,000";
        $s = $this->scan($text, $this->ai(['kind' => 'invoice', 'issuer_name' => 'Farine du Sud', 'document_number' => 'F-778', 'date' => '2026-04-06', 'due_date' => null,
            'total' => '120,000', 'stamp_duty' => '1,000', 'category' => 'goods']));

        $this->assertSame(['posted', []], [$s->status, $s->issues]);
        $this->assertSame([$po->id, '120.000', 'matched'], [$s->vendorBill->purchase_order_id, $s->vendorBill->total_amount, $s->vendorBill->status]);
        // The goods were posted at receipt: only the timbre is new.
        $this->assertSame([1.0, -1.0], [$this->bal('66'), $this->bal(AccountMap::code('payable'))]);
        $this->assertEqualsWithDelta(19, $this->april()['input_vat'], 0.001);

        // Goods without a received order are never guessed.
        $other = $this->scan(str_replace(['F-778', '120,000'], ['F-779', '120,000'], $text), $this->ai(['kind' => 'invoice', 'issuer_name' => 'Farine du Sud', 'document_number' => 'F-779',
            'date' => '2026-04-06', 'total' => '120,000', 'stamp_duty' => '1,000', 'category' => 'goods']));
        $this->assertSame('review', $other->status);
    }

    public function test_papers_that_are_not_expenses_are_held(): void
    {
        CompanyProfile::current()->update(['tax_id' => '7654321B', 'legal_name' => 'Demo SARL']);
        $held = fn (string $text, array $ai) => $this->scan($text, $this->ai($ai))->issues;

        $this->assertContains('not_bookable', $held("Garage Ben Ali\nDEVIS N° 12\nDate 12/04/2026\nTotal TTC 119,000", ['kind' => 'invoice', 'issuer_name' => 'Garage Ben Ali', 'category' => 'maintenance']));
        $this->assertContains('own_document', $held("Demo SARL MF 7654321/B/A/M/000\nFacture N° 55\nDate 12/04/2026\nTotal TTC 119,000", ['kind' => 'invoice', 'issuer_name' => 'Demo', 'issuer_tax_id' => '7654321/B/A/M/000']));
        $this->assertContains('foreign_currency', $held("OVH\nFacture N° 881\nDate 12/04/2026\nTotal TTC 119,00 €", ['kind' => 'invoice', 'issuer_name' => 'OVH', 'currency' => 'EUR', 'total' => '119,00']));
        $this->assertContains('own_page', $held("Recette des Finances\nQuittance N° 881\nDate 12/04/2026\nMontant payé 119,000", ['kind' => 'tax_receipt', 'issuer_name' => 'Recette des Finances']));
        $this->assertContains('date_odd', $held(str_replace('2026', '2024', self::STEG), ['date' => '2024-04-12']));
        // A name the model made up, not printed on the paper.
        $this->assertContains('issuer_unsure', $held("Facture N° 5\nDate 12/04/2026\nTotal TTC 119,000", ['kind' => 'invoice', 'issuer_name' => 'Amazon Web Services', 'category' => 'telecom']));
        $this->assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_the_switch_and_the_supplier_memory(): void
    {
        CompanyProfile::current()->update(['scan_auto_post' => false]);
        $text = "Societe Atlas\nFacture N° 71\nDate 12/04/2026\nTotal TTC 60,000";
        $ai = $this->ai(['kind' => 'invoice', 'issuer_name' => 'Societe Atlas', 'document_number' => '71', 'total' => '60,000', 'net_before_tax' => null, 'vat' => [], 'category' => 'other']);
        $s = $this->scan($text, $ai);
        $this->assertSame(['review', ['category_unsure']], [$s->status, $s->issues]);
        $this->api()->postJson("/api/v1/scans/{$s->id}/book", ['category' => 'maintenance'] + $s->data)->assertOk();

        // The next one goes where a person sent the first.
        CompanyProfile::current()->update(['scan_auto_post' => true]);
        $next = $this->scan(str_replace(['71', '60,000'], ['72', '65,000'], $text), ['document_number' => '72', 'total' => '65,000'] + $ai);
        $this->assertSame(['posted', 'maintenance'], [$next->status, $next->data['category']]);
        $this->assertSame(125.0, $this->bal('615'));
    }

    public function test_a_declared_month_takes_nothing_more(): void
    {
        TaxDeclarationService::lock(TaxDeclarationService::create('2026-03', $this->manager), $this->manager);
        $march = $this->scan(str_replace('12/04/2026', '20/03/2026', self::STEG), $this->ai(['date' => '2026-03-20']));
        $this->assertSame('posted', $march->status);
        $this->assertSame(['2026-03-20', '2026-04-25'], [$march->data['date'], $march->data['booking_date']]);
        $this->assertSame('2026-04-25', $march->vendorBill->bill_date->format('Y-m-d'));
    }

    public function test_only_managers_scan_and_booked_papers_are_kept(): void
    {
        $s = $this->scan(self::STEG, $this->ai());
        $this->api()->deleteJson("/api/v1/scans/{$s->id}")->assertStatus(409);
        $this->api()->getJson('/api/v1/scans')->assertOk()->assertJsonPath('counts.posted', 1);
        $this->api()->getJson('/api/v1/scans/options')->assertOk()->assertJsonPath('categories.0.account', '60611');
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/scans')->assertForbidden();
    }

    /** Slips seen with the real model: thousandfold amounts, labels in the number, a contract number as tax id, "goods" for stationery. */
    public function test_usual_slips_of_the_model_are_put_right(): void
    {
        $s = $this->scan("SONEDE\nFacture N° 0912264410 - Police 4471220\nDate : 07/04/2026\nTotal HT 43,840\nTVA 19 % 8,330\nRedevance ONAS 21,730\nNet à payer 73,900 DT",
            $this->ai(['kind' => 'invoice', 'issuer_name' => 'SONEDE', 'issuer_tax_id' => '4471220', 'document_number' => 'Facture N° 0912264410', 'date' => '2026-04-07', 'total' => '73900.000',
                'net_before_tax' => '43840.000', 'vat' => [['rate' => '19', 'base' => '43840.000', 'amount' => '8330.000']], 'category' => 'water']));
        $this->assertSame(['posted', []], [$s->status, $s->issues]);
        $this->assertSame(['utility_bill', '0912264410', null], [$s->data['kind'], $s->data['number'], $s->data['issuer_tax_id']]);
        $this->assertSame([65.57, 8.33], [$this->bal('60612'), $this->bal('4366')]);

        $t = $this->scan("LIBRAIRIE EL MANAR\nMF 0987654/B/M/000\nTicket N° 004512\nLe 19/04/2026 10:42\nRamette A4 x2 27,800\nTOTAL TTC 47,500 DT\nEspèces 50,000\nRendu 2,500",
            $this->ai(['kind' => 'till_ticket', 'issuer_name' => 'LIBRAIRIE EL MANAR', 'issuer_tax_id' => 'MF 0987654/B/M/000', 'document_number' => 'Ticket N° 004512', 'date' => '2026-04-19',
                'total' => '47,500', 'net_before_tax' => null, 'vat' => [], 'paid' => true, 'payment_method' => 'cash', 'category' => 'goods']));
        $this->assertSame(['posted', [], 'office_supplies', '004512'], [$t->status, $t->issues, $t->data['category'], $t->data['number']]);
        $this->assertSame(-47.5, $this->bal(AccountMap::code('cash')));
    }

    public function test_tunisian_amounts_and_dates(): void
    {
        foreach (['91,250' => 91.25, '1 234,567' => 1234.567, '1.234,567' => 1234.567, '1,234.567' => 1234.567, '45,5 DT' => 45.5, '1 250' => 1250.0, '119,000 TND' => 119.0] as $in => $out) {
            $this->assertSame($out, TextReader::amount($in), $in);
        }
        $this->assertNull(TextReader::amount('néant'));
        $this->assertSame(['2026-04-12', '2026-04-12', null], [TextReader::date('12/04/2026'), TextReader::date('12.04.26'), TextReader::date('45/13/2026')]);
        $this->assertFalse(TextReader::read("Facture\nMontant à payer 10,000\nMajoration si non payée avant le 05/05/2026")['paid']);
        $this->assertTrue(TextReader::read("Facture payée le 05/05/2026")['paid']);
    }
}
