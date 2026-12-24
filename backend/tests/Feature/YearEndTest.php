<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\CompanyProfile;
use App\Models\FiscalObligation;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\Liasse\LiasseSchema;
use App\Services\Liasse\LiasseService;
use App\Support\AccountMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Year-end filings: liasse fiscale (F6001–F6004), NCT income statement, notes, RNE pack. */
class YearEndTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\FeatureFlag::flush();
        AccountMap::flush();
        $this->manager = User::create(['email' => 'm@t.t', 'password' => 'x', 'role' => 'manager']);
        CompanyProfile::current()->update(['legal_name' => 'Société Test SARL', 'tax_id' => '1234567A', 'vat_code' => 'B',
            'category_code' => 'M', 'establishment_code' => '000', 'city' => 'Tunis', 'activity' => 'Commerce de détail']);
        foreach ([['707', 'Ventes de marchandises', 'income'], ['607', 'Achats de marchandises', 'expense']] as [$c, $n, $t]) {
            Account::firstOrCreate(['code' => $c], ['name' => $n, 'type' => $t]);
        }
        $post = fn (string $date, array $lines) => AccountingService::post(lines: $lines, user: $this->manager, memo: 'test', date: $date);
        // 2025: capital paid in, equipment bought.
        $post('2025-06-30', [['account' => '532', 'debit' => 100000], ['account' => '101', 'credit' => 100000]]);
        $post('2025-07-01', [['account' => '22', 'debit' => 30000], ['account' => '532', 'credit' => 30000]]);
        // 2026: a sale, a purchase, depreciation, a loan, a receipt.
        $post('2026-03-10', [['account' => '411', 'debit' => 11900], ['account' => '707', 'credit' => 10000], ['account' => '4367', 'credit' => 1900]]);
        $post('2026-04-10', [['account' => '607', 'debit' => 4000], ['account' => '401', 'credit' => 4000]]);
        $post('2026-12-31', [['account' => '6811', 'debit' => 3000], ['account' => '282', 'credit' => 3000]]);
        $post('2026-05-01', [['account' => '532', 'debit' => 20000], ['account' => '164', 'credit' => 20000]]);
        $post('2026-06-01', [['account' => '532', 'debit' => 5000], ['account' => '411', 'credit' => 5000]]);
    }

    public function test_liasse_files_match_the_dgi_schemas_and_tie_together(): void
    {
        $b = LiasseService::build(2026);
        $this->assertSame([], $b['errors']);
        $this->assertSame(['F6001-1234567A-2026.xml', 'F6002-1234567A-2026.xml', 'F6003-1234567A-2026.xml', 'F6004-1234567A-2026.xml'], array_keys($b['files']));
        [$f1, $f2, $f3, $f4] = array_values($b['data']['forms']);

        // Income statement (millimes): sales 10 000, purchases 4 000, depreciation 3 000 → result 3 000.
        $this->assertSame(10000000, $f3['F60030004']);
        $this->assertSame(4000000, $f3['F60030026']);
        $this->assertSame(3000000, $f3['F60030047']);
        $this->assertSame(3000000, $f3['F60030084']);
        $this->assertSame(0, $f3['F60030173']);                               // N-1 result: nothing in 2025

        // Bilan: equipment 30 000 gross, 3 000 depreciation; bank 95 000; customers 6 900.
        $this->assertSame(30000000, $f1['F60010017']);
        $this->assertSame(3000000, $f1['F60011017']);
        $this->assertSame(27000000, $f1['F60012017']);
        $this->assertSame(95000000, $f1['F60012065']);
        $this->assertSame(70000000, $f1['F60013065']);                         // N-1 column
        $this->assertSame(6900000, $f1['F60012045']);
        $this->assertSame($f1['F60012068'], $f2['F60020053']);                 // actif = passif
        $this->assertSame(3000000, $f2['F60020007']);                          // result of the year
        $this->assertSame(20000000, $f2['F60020012']);                         // bank loan
        $this->assertSame(4000000, $f2['F60020033']);                          // suppliers
        $this->assertSame(1900000, $f2['F60020041']);                          // State (TVA)

        // Cash flow ties to the change in cash: 70 000 → 95 000.
        $this->assertSame(70000000, $f4['F60040026']);
        $this->assertSame(95000000, $f4['F60040027']);
        $this->assertSame(25000000, $f4['F60040025']);
        $this->assertSame(20000000, $f4['F60040020']);                          // loan received
        $this->assertSame(0, $f4['F60040010']);                                 // nothing left unexplained

        $xml = $b['files']['F6003-1234567A-2026.xml'];
        $this->assertStringContainsString('<lf:MatriculeFiscalDeclarant>1234567ABM000</lf:MatriculeFiscalDeclarant>', $xml);
        $this->assertStringContainsString('<lf:DateClotureExercice>31/12/2026</lf:DateClotureExercice>', $xml);
    }

    public function test_schema_check_catches_a_bad_file_and_a_short_matricule_is_refused(): void
    {
        $xml = LiasseService::build(2026)['files']['F6001-1234567A-2026.xml'];
        $this->assertNotEmpty(LiasseSchema::validate(str_replace('<lf:F60010017>30000000</lf:F60010017>', '<lf:F60010017>-5</lf:F60010017>', $xml), 'F6001'));

        CompanyProfile::current()->update(['tax_id' => '1234567', 'vat_code' => 'A']);   // the code TVA is missing
        $this->actingAs($this->manager, 'api')->get('/api/v1/year-end/liasse?year=2026')->assertStatus(422);
        $this->actingAs($this->manager, 'api')->getJson('/api/v1/year-end?year=2026')->assertOk()
            ->assertJson(fn ($j) => $j->where('liasse_error', fn ($e) => str_contains((string) $e, '13-character'))->etc());
    }

    public function test_screen_dinars_unit_and_downloads(): void
    {
        $api = $this->actingAs($this->manager, 'api');
        $res = $api->getJson('/api/v1/year-end?year=2026')->assertOk()->assertJsonPath('liasse_error', null)
            ->assertJsonPath('deadlines.rne', '2027-07-31');
        $this->assertEqualsWithDelta(3000, collect($res->json('income_statement'))->firstWhere('code', 'F60030084')['n'], 0.001);
        $this->assertEqualsWithDelta($res->json('checks.total_assets'), $res->json('checks.total_liabilities'), 0.001);

        $zip = $api->get('/api/v1/year-end/liasse?year=2026&nature=P')->assertOk();
        $this->assertSame('application/zip', $zip->headers->get('content-type'));
        $api->get('/api/v1/year-end/income-statement?year=2026')->assertOk();
        $api->get('/api/v1/year-end/pack?year=2026')->assertOk();

        CompanyProfile::current()->update(['liasse_amount_unit' => 'dinars']);
        $this->assertSame(3000, LiasseService::compute(2026)['forms']['F6003']['F60030084']);
    }

    public function test_notes_keep_their_text_and_list_assets_debts_and_commitments(): void
    {
        $api = $this->actingAs($this->manager, 'api');
        $n = $api->getJson('/api/v1/year-end/notes?year=2026')->assertOk();
        $this->assertStringContainsString('NCT 01', $n->json('texts.basis'));

        $api->putJson('/api/v1/year-end/notes', ['year' => 2026, 'key' => 'key_events', 'body' => 'Ouverture d\'un second magasin à Sousse.'])
            ->assertOk()->assertJsonPath('texts.key_events', 'Ouverture d\'un second magasin à Sousse.');
        $api->putJson('/api/v1/year-end/notes', ['year' => 2026, 'key' => 'not_a_section', 'body' => 'x'])->assertStatus(422);
        $api->get('/api/v1/year-end/notes/pdf?year=2026')->assertOk();

        $employee = User::create(['email' => 'e@t.t', 'password' => 'x', 'role' => 'employee']);
        $this->actingAs($employee, 'api')->getJson('/api/v1/year-end?year=2026')->assertForbidden();
    }

    public function test_rne_deadline_is_in_the_fiscal_calendar(): void
    {
        $o = FiscalObligation::where('code', 'rne_financial_statements')->firstOrFail();
        $this->assertSame([7], array_map('intval', $o->months));
        $this->assertSame(31, (int) $o->day);
    }
}
