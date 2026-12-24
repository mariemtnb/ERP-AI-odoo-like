<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CompanyProfile;
use App\Models\Journal;
use App\Support\AccountMap;
use App\Support\LegalValidation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Localization settings: company fiscal profile, accounting journals and the
 * semantic account mapping every posting service resolves through.
 */
class LocalizationController extends Controller
{
    // ---------- company profile ----------

    public function profile()
    {
        $profile = CompanyProfile::current();

        return response()->json($profile->toApi() + [
            'warnings' => $this->profileWarnings($profile),
        ]);
    }

    /** @return string[] advisory only — see LegalValidation */
    private function profileWarnings(CompanyProfile $profile): array
    {
        return LegalValidation::checkTaxId($profile->tax_id);
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'trade_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'country' => ['sometimes', 'string', 'size:2'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email'],

            'tax_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'vat_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'category_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'establishment_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'trade_register' => ['sometimes', 'nullable', 'string', 'max:40'],
            'customs_code' => ['sometimes', 'nullable', 'string', 'max:40'],

            'fiscal_regime' => ['sometimes', Rule::in(CompanyProfile::REGIMES)],
            'vat_registered' => ['sometimes', 'boolean'],
            'default_vat_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'withholding_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'stamp_duty_amount' => ['sometimes', 'numeric', 'min:0'],
            'stamp_duty_enabled' => ['sometimes', 'boolean'],
            'stamp_duty_brackets' => ['sometimes', 'nullable', 'array', 'max:10'],
            'stamp_duty_brackets.*.from' => ['required', 'numeric', 'min:0'],
            'stamp_duty_brackets.*.amount' => ['required', 'numeric', 'min:0'],
            'activity' => ['sometimes', 'nullable', 'string', 'max:150'],
            'liasse_amount_unit' => ['sometimes', 'in:millimes,dinars'],
            'vat_withholding_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'vat_withholding_threshold' => ['sometimes', 'numeric', 'min:0'],
            'pos_onsite' => ['sometimes', 'boolean'],
            'pos_onsite_category' => ['sometimes', 'nullable', Rule::in(array_keys(\App\Services\Pos\RegisterService::DEADLINES))],
            'pos_register_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'pos_imdf' => ['sometimes', 'nullable', 'string', 'max:60'],
            'quote_validity_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'quote_auto_confirm' => ['sometimes', 'boolean'],
            'cash_limit' => ['sometimes', 'numeric', 'min:0'],
            'cash_fine_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'cash_fine_minimum' => ['sometimes', 'numeric', 'min:0'],
            'cash_identity_penalty_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'tfp_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'foprolos_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'tcl_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'fodec_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'declaration_due_day' => ['sometimes', 'integer', 'min:1', 'max:31'],
            'recette_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'recette_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'late_penalty_monthly_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'late_penalty_fixed_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'late_penalty_fixed_after_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'corporate_tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'einvoice_scope' => ['sometimes', Rule::in(['off', 'selected', 'business', 'all'])],
            'einvoice_since' => ['sometimes', 'nullable', 'date'],
            'einvoice_category_ids' => ['sometimes', 'nullable', 'array'],
            'einvoice_category_ids.*' => ['integer', 'exists:categories,id'],
            'cnss_employer_number' => ['sometimes', 'nullable', 'string', 'max:10'],
            'cnss_operating_code' => ['sometimes', 'nullable', 'string', 'size:2'],
            'late_interest_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'dunning_days' => ['sometimes', 'array', 'size:3'],
            'dunning_days.*' => ['integer', 'min:0', 'max:365'],
            'dunning_repeat_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'sms_gateway_url' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^(https?:\/\/.*)?$/'],
            'cheque_cnp_working_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'cheque_regularisation_months' => ['sometimes', 'integer', 'min:1', 'max:36'],
            'minimum_tax_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'minimum_tax_floor' => ['sometimes', 'numeric', 'min:0'],
            'css_company_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'css_company_minimum' => ['sometimes', 'numeric', 'min:0'],
            'provisional_installment_rate' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'fiscal_year_start_month' => ['sometimes', 'integer', 'min:1', 'max:12'],

            'currency' => ['sometimes', 'string', 'size:3'],
            'currency_decimals' => ['sometimes', 'integer', 'min:0', 'max:3'],
            'locale' => ['sometimes', Rule::in(CompanyProfile::LOCALES)],

            'invoice_number_format' => ['sometimes', 'string', 'max:60'],
            'default_payment_terms_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'late_payment_grace_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'enforce_legal_validation' => ['sometimes', 'boolean'],
        ]);

        foreach ($data as $key => $value) {
            if ($value === null && ! in_array($key, ['opening_date', 'stamp_duty_brackets', 'dunning_days', 'einvoice_since', 'einvoice_category_ids'], true)) {
                $data[$key] = '';
            }
        }

        $profile = CompanyProfile::current();
        $warnings = LegalValidation::checkTaxId($data['tax_id'] ?? $profile->tax_id);

        // Enforcement is opt-in: by default an odd-looking identifier is
        // reported, not rejected.
        if ($warnings && LegalValidation::isEnforced()) {
            return response()->json(['detail' => $warnings[0], 'errors' => ['tax_id' => $warnings]], 422);
        }

        $profile->update($data);

        return response()->json($profile->refresh()->toApi() + ['warnings' => $warnings]);
    }

    // ---------- journals ----------

    public function journals()
    {
        return response()->json([
            'results' => Journal::orderBy('code')->get()
                ->map(fn (Journal $j) => $j->toApi())->values()->all(),
        ]);
    }

    public function storeJournal(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'unique:journals,code'],
            'name' => ['required', 'string', 'max:100'],
            'name_fr' => ['sometimes', 'nullable', 'string', 'max:100'],
            'type' => ['required', Rule::in(Journal::TYPES)],
        ]);
        $data['name_fr'] ??= '';

        return response()->json(Journal::create($data)->toApi(), 201);
    }

    // ---------- account mapping ----------

    public function mappings()
    {
        return response()->json([
            'results' => AccountMapping::orderBy('key')->get()
                ->map(fn (AccountMapping $m) => $m->toApi())->values()->all(),
            'required_keys' => AccountMapping::KEYS,
        ]);
    }

    /**
     * Re-point one or more semantic keys. This is the supported way to adapt
     * the books to a company's own chart of accounts.
     */
    public function updateMappings(Request $request)
    {
        $data = $request->validate([
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.key' => ['required', 'string', 'max:40'],
            'mappings.*.account_code' => ['required', 'string', 'max:10'],
        ]);

        // Refuse codes that do not exist: a typo here would silently misfile
        // every future posting.
        $codes = collect($data['mappings'])->pluck('account_code')->unique();
        $known = Account::whereIn('code', $codes)->pluck('code');
        $unknown = $codes->diff($known);
        if ($unknown->isNotEmpty()) {
            return response()->json([
                'detail' => 'Unknown account code(s): ' . $unknown->implode(', '),
                'errors' => ['mappings' => $unknown->values()->all()],
            ], 422);
        }

        DB::transaction(function () use ($data) {
            foreach ($data['mappings'] as $row) {
                AccountMapping::updateOrCreate(
                    ['key' => $row['key']],
                    ['account_code' => $row['account_code']]
                );
            }
        });
        AccountMap::flush();

        return response()->json([
            'results' => AccountMapping::orderBy('key')->get()
                ->map(fn (AccountMapping $m) => $m->toApi())->values()->all(),
        ]);
    }

    /**
     * Switch the whole mapping to a chart template.
     *
     * `tunisia` points the keys at the Tunisian accounts seeded by the
     * localization migration; `default` restores the generic chart. Accounts
     * themselves are never deleted, so this is reversible and history keeps
     * resolving.
     */
    public function applyChartTemplate(Request $request)
    {
        $data = $request->validate([
            'template' => ['required', Rule::in(['tunisia', 'default'])],
        ]);

        $tunisia = [
            'receivable' => '411',
            'payable' => '401',
            'cash' => '54',
            'bank' => '532',
            'cheques_receivable' => '414',
            'cheques_in_collection' => '5112',
            'cheques_payable' => '404',
            'notes_receivable' => '413',
            'notes_in_collection' => '5113',
            'notes_payable' => '403',
            'customer_advances' => '4191',
            'supplier_advances' => '4091',
            'doubtful_receivable' => '416',
            'vat_collected' => '4367',
            'vat_deductible' => '4366',
            'stamp_duty' => '4458',
            'withholding_payable' => '4322',
            'withholding_receivable' => '4341',
            'bank_fees' => '627',
            'suspense' => '461',
        ];

        $default = [
            'receivable' => '1100',
            'payable' => '2000',
            'cash' => '1000',
            'bank' => '1000',
        ];

        $map = $data['template'] === 'tunisia' ? $tunisia : $default;

        DB::transaction(function () use ($map) {
            foreach ($map as $key => $code) {
                if (Account::where('code', $code)->exists()) {
                    AccountMapping::updateOrCreate(['key' => $key], ['account_code' => $code]);
                }
            }
        });
        AccountMap::flush();

        return response()->json([
            'detail' => "Applied the '{$data['template']}' chart template.",
            'results' => AccountMapping::orderBy('key')->get()
                ->map(fn (AccountMapping $m) => $m->toApi())->values()->all(),
        ]);
    }
}
