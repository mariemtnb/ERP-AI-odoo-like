<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Payment;
use App\Models\PaymentInstrument;
use App\Models\PayrollRun;
use App\Models\PayrollSetting;
use App\Models\Supplier;
use App\Models\User;
use App\Services\InstrumentService;
use App\Services\PayrollService;
use App\Services\StatementFileService;
use App\Support\AccountMap;
use App\Support\ArabicAmount;
use App\Support\ArabicShaper;
use App\Support\LegalValidation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Statement mapping, bordereaux de remise, bank forms and salary transfer file. */
class BankingToolsTest extends TestCase
{
    use RefreshDatabase;

    private const RIB = '14207207100707129648';   // published example, valid key

    private User $manager;

    private BankAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        AccountMap::flush();
        \App\Models\FeatureFlag::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        $this->account = BankAccount::create([
            'bank_id' => Bank::where('code', 'BIAT')->value('id'), 'label' => 'Compte courant', 'rib' => self::RIB,
        ]);
    }

    private static function rib(string $first18): string
    {
        $rest = 0;
        foreach (str_split($first18.'00') as $d) {
            $rest = ($rest * 10 + (int) $d) % 97;
        }

        return $first18.sprintf('%02d', 97 - $rest);
    }

    private function cheque(float $amount, array $extra = []): PaymentInstrument
    {
        return InstrumentService::create($extra + [
            'kind' => 'cheque', 'direction' => 'incoming', 'amount' => $amount, 'issue_date' => now()->toDateString(),
            'instrument_reference' => 'C'.(int) $amount, 'counterparty_name' => 'Client Test',
        ], $this->manager);
    }

    private function xlsx(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'x');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::OVERWRITE);
        $strings = [];
        $xml = '';
        foreach ($rows as $r => $row) {
            $xml .= '<row r="'.($r + 1).'">';
            foreach ($row as $c => $v) {
                if ($v === null) {
                    continue;
                }
                $ref = chr(65 + $c).($r + 1);
                if (is_string($v) && $v[0] !== '#') {
                    $strings[] = "<si><t>{$v}</t></si>";
                    $xml .= "<c r=\"{$ref}\" t=\"s\"><v>".(count($strings) - 1).'</v></c>';
                } else {
                    $xml .= "<c r=\"{$ref}\"><v>".ltrim((string) $v, '#').'</v></c>';
                }
            }
            $xml .= '</row>';
        }
        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
        $zip->addFromString('xl/sharedStrings.xml', "<sst {$ns}>".implode('', $strings).'</sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', "<worksheet {$ns}><sheetData>{$xml}</sheetData></worksheet>");
        $zip->close();

        return file_get_contents($path);
    }

    // ---------- statement files ----------

    public function test_xlsx_statement_with_preamble_excel_dates_and_split_columns(): void
    {
        $content = $this->xlsx([
            ['RELEVE DE COMPTE'],
            ['Date opération', 'Libellé', null, 'Débit', 'Crédit'],
            [46086, 'VIREMENT RECU', null, null, 1200.5],    // 05/03/2026
            [46088, 'FRAIS', null, '#1.2E1', null],
            ['TOTAL', null, null, 12, 1200.5],
        ]);

        $res = $this->actingAs($this->manager, 'api')->post('/api/v1/bank-transactions/preview', [
            'file' => UploadedFile::fake()->createWithContent('releve.xlsx', $content),
        ])->assertOk();

        $this->assertSame(2, $res->json('count'));
        $this->assertSame(1, $res->json('ignored'));
        $this->assertSame('2026-03-05', $res->json('rows.0.operation_date'));
        $this->assertEqualsWithDelta(1200.5, $res->json('rows.0.amount'), 0.0001);
        $this->assertEqualsWithDelta(-12, $res->json('rows.1.amount'), 0.0001);
    }

    public function test_unknown_headers_are_mapped_by_hand_then_remembered(): void
    {
        $csv = "Jour;Texte;Somme\n03/05/2026;Achat;150,000\n03/06/2026;Vente;-80,500\n";
        $file = fn (?string $c = null) => UploadedFile::fake()->createWithContent('r.csv', $c ?? $csv);
        $api = $this->actingAs($this->manager, 'api');

        $first = $api->post('/api/v1/bank-transactions/preview', ['file' => $file(), 'bank_account_id' => $this->account->id])->assertOk();
        $this->assertNotNull($first->json('problem'));
        $this->assertSame(['Jour', 'Texte', 'Somme'], $first->json('grid.0'));

        $mapping = json_encode(['header_row' => 0, 'date_format' => 'mdy', 'inverted' => true, 'columns' => ['date' => 0, 'label' => 1, 'amount' => 2]]);
        $api->post('/api/v1/bank-transactions/import', [
            'bank_account_id' => $this->account->id, 'file' => $file(), 'mapping' => $mapping, 'save_mapping' => '1',
        ])->assertCreated()->assertJson(['imported' => 2]);
        // Month first, and the bank's sign is turned round.
        $this->assertTrue(BankTransaction::whereDate('operation_date', '2026-03-05')->where('amount', -150)->exists());

        // Next month: a line above the headers, same layout → recognised.
        $next = $api->post('/api/v1/bank-transactions/preview', [
            'bank_account_id' => $this->account->id, 'file' => $file("Extrait;;\nJour;Texte;Somme\n04/07/2026;Achat;10,000\n"),
        ])->assertOk();
        $this->assertTrue($next->json('saved_mapping'));
        $this->assertSame('2026-04-07', $next->json('rows.0.operation_date'));
        $this->assertEqualsWithDelta(-10, $next->json('rows.0.amount'), 0.0001);
    }

    public function test_windows_encoded_csv_and_bad_files(): void
    {
        $grid = StatementFileService::grid(mb_convert_encoding("Date;Libellé;Débit;Crédit\n05/03/2026;Chèque;;10,000\n", 'Windows-1252', 'UTF-8'), 'csv');
        $this->assertSame('Libellé', $grid[0][1]);
        $this->assertCount(1, StatementFileService::parse($grid, StatementFileService::guess($grid))['rows']);

        foreach (['r.xls', 'r.xlsx', 'r.pdf'] as $name) {
            $this->actingAs($this->manager, 'api')->post('/api/v1/bank-transactions/preview', [
                'file' => UploadedFile::fake()->createWithContent($name, 'nonsense'),
            ])->assertStatus(422);
        }
    }

    // ---------- proposals ----------

    public function test_only_unambiguous_lines_are_proposed_and_accepted(): void
    {
        $customer = Customer::create(['name' => 'Client A']);
        $pay = fn (float $amount, string $method = 'bank_transfer') => Payment::create([
            'number' => uniqid('P'), 'direction' => Payment::DIRECTION_IN, 'method' => $method, 'amount' => $amount,
            'payment_date' => now()->toDateString(), 'customer_id' => $customer->id, 'created_by' => $this->manager->id,
        ]);
        $line = fn (float $amount) => BankTransaction::create([
            'bank_account_id' => $this->account->id, 'operation_date' => now()->toDateString(), 'label' => 'VIR', 'amount' => $amount, 'source' => 'manual',
        ]);
        $good = $pay(500);
        $tx = $line(500);
        $pay(200);
        $pay(200);
        $line(200);          // two candidates
        $pay(300, 'cash');
        $line(300);          // cash never reaches the bank by itself
        $cheque = $this->cheque(700);
        InstrumentService::deposit($cheque, $this->manager, $this->account->id);
        $line(700);

        $api = $this->actingAs($this->manager, 'api');
        $found = $api->getJson("/api/v1/reconciliation/proposals?bank_account={$this->account->id}")->assertOk()->json('results');
        $this->assertEqualsCanonicalizing([500.0, 700.0], array_map(fn ($p) => (float) $p['suggestion']['amount'], $found));

        $api->postJson('/api/v1/reconciliation/proposals', [
            'bank_account_id' => $this->account->id,
            'items' => [
                ...array_map(fn ($p) => ['transaction_id' => $p['transaction']['id'], 'type' => $p['suggestion']['type'], 'id' => $p['suggestion']['id']], $found),
                ['transaction_id' => $tx->id, 'type' => 'payment', 'id' => $good->id],
            ],
        ])->assertOk()->assertJson(['matched' => 2])->assertJsonCount(1, 'errors');

        $this->assertSame('matched', $tx->refresh()->status);
        $this->assertSame('cleared', $cheque->refresh()->status);
    }

    // ---------- bordereau ----------

    public function test_a_bordereau_deposits_its_cheques_once(): void
    {
        $a = $this->cheque(100.5);
        $b = $this->cheque(200);
        InstrumentService::deposit($b, $this->manager, $this->account->id);
        $api = $this->actingAs($this->manager, 'api');

        $api->getJson("/api/v1/bank-remittances/candidates?kind=cheque&bank_account={$this->account->id}")->assertOk()->assertJsonCount(2, 'results');
        $body = ['kind' => 'cheque', 'bank_account_id' => $this->account->id, 'remittance_date' => now()->toDateString(), 'instrument_ids' => [$a->id, $b->id]];
        $res = $api->postJson('/api/v1/bank-remittances', $body)->assertCreated();
        $this->assertSame('300.500', $res->json('total'));
        $this->assertSame('deposited', $a->refresh()->status);
        // Each cheque reached the collection account exactly once.
        $code = AccountMap::code(InstrumentService::accountKey($a, 'collection'));
        $this->assertEqualsWithDelta(300.5, DB::table('journal_entry_lines as l')->join('accounts as c', 'c.id', '=', 'l.account_id')
            ->where('c.code', $code)->sum(DB::raw('l.debit - l.credit')), 0.001);

        $api->postJson('/api/v1/bank-remittances', $body)->assertStatus(422);
        $pdf = $api->get("/api/v1/bank-remittances/{$res->json('id')}/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    // ---------- printing ----------

    public function test_arabic_amounts(): void
    {
        foreach ([
            '1' => 'دينار واحد',
            '2' => 'ديناران',
            '3' => 'ثلاثة دنانير',
            '11' => 'أحد عشر دينارا',
            '25' => 'خمسة وعشرون دينارا',
            '100' => 'مائة دينار',
            '101' => 'مائة ودينار واحد',
            '200' => 'مائتا دينار',
            '2000' => 'ألفا دينار',
            '3005' => 'ثلاثة آلاف وخمسة دنانير',
            '1250.500' => 'ألف ومائتان وخمسون دينارا وخمسمائة مليم',
            '200000' => 'مائتا ألف دينار',
            '15000' => 'خمسة عشر ألف دينار',
            '0.750' => 'سبعمائة وخمسون مليما',
        ] as $n => $words) {
            $this->assertSame($words, ArabicAmount::dinars((float) $n), "amount {$n}");
        }
    }

    public function test_arabic_letters_are_joined_and_reversed(): void
    {
        // لا is one sign; باب = initial ba, final alef, isolated ba.
        $this->assertSame(mb_chr(0xFEFB), ArabicShaper::visual('لا'));
        $this->assertSame(mb_chr(0xFE8F).mb_chr(0xFE8E).mb_chr(0xFE91), ArabicShaper::visual('باب'));
        $this->assertSame('Tunis 2026', ArabicShaper::visual('Tunis 2026'));
        $this->assertStringContainsString('2026', ArabicShaper::visual('تونس 2026'));
    }

    public function test_cheque_and_traite_printing_with_saved_positions(): void
    {
        $api = $this->actingAs($this->manager, 'api');
        $layout = $api->getJson("/api/v1/bank-accounts/{$this->account->id}/tools")->assertOk()->json('print_layouts.cheque');
        $layout['fields']['amount']['x'] = 99.5;
        $layout['width'] = 180;
        $api->putJson("/api/v1/bank-accounts/{$this->account->id}/print-layouts/cheque", $layout)->assertOk()
            ->assertJsonPath('print_layouts.cheque.fields.amount.x', 99.5);

        $supplier = Supplier::create(['name' => 'Fournisseur']);
        $out = $this->cheque(1250.5, ['direction' => 'outgoing', 'supplier_id' => $supplier->id, 'bank_account_id' => $this->account->id]);
        foreach (['fr', 'ar'] as $lang) {
            $pdf = $api->get("/api/v1/instruments/{$out->id}/print?lang={$lang}")->assertOk()->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertStringContainsString('/MediaBox [0.000 0.000 510.236 ', $pdf);   // 180 mm
        }
        $api->get("/api/v1/bank-accounts/{$this->account->id}/print-layouts/traite/test?lang=ar")->assertOk();
        // The customer writes their own cheque.
        $api->getJson("/api/v1/instruments/{$this->cheque(10)->id}/print")->assertStatus(422);
    }

    // ---------- salary transfer ----------

    private function payRunWith(array $ribs): PayrollRun
    {
        PayrollSetting::current()->update([
            'cnss_employee_rate' => 0, 'cnss_employer_rate' => 0, 'job_loss_employee_rate' => 0, 'job_loss_employer_rate' => 0, 'css_rate' => 0, 'expense_abatement_rate' => 0,
            'expense_abatement_cap' => 0, 'head_of_family_deduction' => 0, 'child_deduction' => 0,
            'irpp_brackets' => [['upto' => null, 'rate' => 0]],
        ]);
        foreach ($ribs as $n => $rib) {
            Employee::create(['code' => 'E'.($n + 1), 'first_name' => 'Ali', 'last_name' => "Ben; Salah{$n}", 'base_salary' => 1000 + $n * 0.5, 'rib' => $rib]);
        }

        return PayrollService::createRun('2026-11-01', $this->manager);
    }

    public function test_rib_control_key(): void
    {
        $this->assertTrue(LegalValidation::isValidRib('14 207 2071007071296 48'));
        $this->assertFalse(LegalValidation::isValidRib('14207207100707129649'));
        $this->assertFalse(LegalValidation::isValidRib(str_repeat('0', 20)));
        $this->assertFalse(LegalValidation::isValidRib('123'));
    }

    public function test_salary_file_is_refused_until_every_rib_is_right(): void
    {
        $run = $this->payRunWith([self::rib('080060000000000123'), '']);
        $url = "/api/v1/payroll/runs/{$run->id}/transfer?bank_account={$this->account->id}";
        $api = $this->actingAs($this->manager, 'api');

        $api->getJson($url)->assertStatus(422);   // still a draft
        PayrollService::approveRun($run, $this->manager);

        $this->assertSame('missing_rib', $api->getJson($url)->assertOk()->json('problems.0.problem'));
        $api->getJson("{$url}&export=file")->assertStatus(422);

        Employee::where('code', 'E2')->update(['rib' => self::rib('100000000000000777')]);
        $file = $api->get("{$url}&export=file")->assertOk()->getContent();
        $lines = explode("\r\n", trim($file));
        $this->assertCount(3, $lines);
        // The ; in the name did not add a column.
        $this->assertSame(self::rib('080060000000000123').';Ali Ben Salah0;1000.000;SALAIRE 11/2026;E1', $lines[1]);
        $this->assertStringStartsWith('%PDF', $api->get("{$url}&export=pdf")->assertOk()->getContent());
    }

    public function test_fixed_width_format_never_cuts_an_amount(): void
    {
        $run = PayrollService::approveRun($this->payRunWith([self::rib('080060000000000123'), self::rib('100000000000000777')]), $this->manager);
        $api = $this->actingAs($this->manager, 'api');
        $format = ['extension' => 'txt', 'encoding' => 'ascii', 'uppercase' => true,
            'header' => '1{company_rib}{date|dmY}{count:04}{total_millimes:015}', 'line' => '2{seq:06}{rib}{name:12}{amount_millimes:012}', 'footer' => ''];
        $save = fn (array $f) => $api->putJson("/api/v1/bank-accounts/{$this->account->id}/transfer-format", $f);
        $url = "/api/v1/payroll/runs/{$run->id}/transfer?bank_account={$this->account->id}&date=2026-11-30&export=file";

        $save(['line' => '{iban}'] + $format)->assertStatus(422);
        $save(['line' => '{rib'] + $format)->assertStatus(422);
        $save($format)->assertOk();
        $this->assertSame(
            '1'.self::RIB.'301120260002000000002000500'."\r\n"
            .'2000001'.self::rib('080060000000000123').'ALI BEN SALA000001000000'."\r\n"
            .'2000002'.self::rib('100000000000000777').'ALI BEN SALA000001000500'."\r\n",
            $api->get($url)->assertOk()->getContent()
        );

        $save(['line' => '{amount_millimes:04}'] + $format)->assertOk();
        $api->getJson($url)->assertStatus(422);
    }

    public function test_employees_have_no_access(): void
    {
        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $run = $this->payRunWith([self::RIB]);
        $api = $this->actingAs($employee, 'api');
        foreach (["bank-accounts/{$this->account->id}/tools", 'bank-remittances', "payroll/runs/{$run->id}/transfer?bank_account={$this->account->id}",
            "reconciliation/proposals?bank_account={$this->account->id}"] as $url) {
            $api->getJson("/api/v1/{$url}")->assertStatus(403);
        }
    }
}
