<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Company fiscal identity and localization settings — a single row.
 *
 * Everything here is data, not code: tax identifiers, VAT rate, stamp duty,
 * numbering format and payment terms are edited in Settings so a change in
 * administrative practice never requires a deployment.
 */
class CompanyProfile extends Model
{
    public const REGIMES = ['reel', 'forfaitaire', 'export', 'exempt'];
    public const LOCALES = ['fr', 'ar', 'en'];

    protected $fillable = [
        'legal_name', 'trade_name', 'address', 'city', 'postal_code', 'country',
        'phone', 'email',
        'tax_id', 'vat_code', 'category_code', 'establishment_code',
        'trade_register', 'customs_code',
        'fiscal_regime', 'vat_registered', 'default_vat_rate', 'withholding_rate',
        'stamp_duty_amount', 'stamp_duty_enabled', 'stamp_duty_brackets', 'fiscal_year_start_month',
        'liasse_amount_unit', 'vat_withholding_rate', 'vat_withholding_threshold',
        'cash_limit', 'cash_fine_rate', 'cash_fine_minimum', 'cash_identity_penalty_rate',
        'activity', 'tfp_rate', 'foprolos_rate', 'tcl_rate', 'fodec_rate', 'declaration_due_day', 'recette_name', 'recette_code',
        'late_penalty_monthly_rate', 'late_penalty_fixed_rate', 'late_penalty_fixed_after_days',
        'cnss_employer_number', 'cnss_operating_code',
        'late_interest_rate', 'dunning_days', 'dunning_repeat_days', 'sms_gateway_url', 'cheque_cnp_working_days', 'cheque_regularisation_months',
        'corporate_tax_rate', 'minimum_tax_rate', 'minimum_tax_floor', 'css_company_rate', 'css_company_minimum', 'provisional_installment_rate',
        'currency', 'currency_decimals', 'locale',
        'invoice_number_format', 'default_payment_terms_days', 'late_payment_grace_days',
        'enforce_legal_validation', 'einvoice_scope', 'einvoice_since', 'einvoice_category_ids',
        'pos_onsite', 'pos_onsite_category', 'pos_register_id', 'pos_imdf', 'scan_auto_post',
        'quote_validity_days', 'quote_auto_confirm',
    ];

    protected function casts(): array
    {
        return [
            'vat_registered' => 'boolean',
            'pos_onsite' => 'boolean',
            'scan_auto_post' => 'boolean',
            'quote_auto_confirm' => 'boolean',
            'einvoice_since' => 'date:Y-m-d',
            'einvoice_category_ids' => 'array',
            'stamp_duty_enabled' => 'boolean',
            'enforce_legal_validation' => 'boolean',
            'default_vat_rate' => 'decimal:2',
            'withholding_rate' => 'decimal:2',
            'stamp_duty_amount' => 'decimal:3',
            'stamp_duty_brackets' => 'array',
            'tfp_rate' => 'decimal:2',
            'late_interest_rate' => 'decimal:2',
            'dunning_days' => 'array',
            'foprolos_rate' => 'decimal:2',
            'tcl_rate' => 'decimal:3',
            'fodec_rate' => 'decimal:2',
            'late_penalty_monthly_rate' => 'decimal:2',
            'late_penalty_fixed_rate' => 'decimal:2',
        ];
    }

    /** The singleton profile, created on demand so the API never 404s. */
    public static function current(): self
    {
        return static::query()->orderBy('id')->firstOrCreate([], ['country' => 'TN', 'currency' => 'TND']);
    }

    /** VAT rate (percent) used when a document line does not give its own. */
    public static function defaultVatRate(): float
    {
        return (float) (static::current()->default_vat_rate ?? 0);
    }

    /**
     * Full fiscal identifier as it is usually written on Tunisian invoices:
     * matricule / VAT code / category / establishment. Purely presentational —
     * the parts are stored separately and any of them may be blank.
     */
    public function fullTaxId(): string
    {
        $parts = array_filter([
            $this->tax_id, $this->vat_code, $this->category_code, $this->establishment_code,
        ], fn ($p) => $p !== null && $p !== '');

        return implode('/', $parts);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'legal_name' => $this->legal_name,
            'trade_name' => $this->trade_name,
            'address' => $this->address,
            'city' => $this->city,
            'postal_code' => $this->postal_code,
            'country' => $this->country,
            'phone' => $this->phone,
            'email' => $this->email,
            'tax_id' => $this->tax_id,
            'vat_code' => $this->vat_code,
            'category_code' => $this->category_code,
            'establishment_code' => $this->establishment_code,
            'full_tax_id' => $this->fullTaxId(),
            'trade_register' => $this->trade_register,
            'customs_code' => $this->customs_code,
            'fiscal_regime' => $this->fiscal_regime,
            'vat_registered' => $this->vat_registered,
            'default_vat_rate' => (string) $this->default_vat_rate,
            'withholding_rate' => (string) $this->withholding_rate,
            'stamp_duty_amount' => (string) $this->stamp_duty_amount,
            'stamp_duty_enabled' => $this->stamp_duty_enabled,
            'stamp_duty_brackets' => $this->stamp_duty_brackets ?? [],
            'activity' => $this->activity,
            'liasse_amount_unit' => $this->liasse_amount_unit ?? 'millimes',
            'vat_withholding_rate' => $this->vat_withholding_rate,
            'vat_withholding_threshold' => $this->vat_withholding_threshold,
            'cash_limit' => $this->cash_limit,
            'pos_onsite' => (bool) $this->pos_onsite,
            'pos_onsite_category' => $this->pos_onsite_category,
            'pos_register_id' => $this->pos_register_id,
            'pos_imdf' => $this->pos_imdf,
            'cash_fine_rate' => $this->cash_fine_rate,
            'cash_fine_minimum' => $this->cash_fine_minimum,
            'cash_identity_penalty_rate' => $this->cash_identity_penalty_rate,
            'tfp_rate' => (string) $this->tfp_rate,
            'foprolos_rate' => (string) $this->foprolos_rate,
            'tcl_rate' => (string) $this->tcl_rate,
            'fodec_rate' => (string) $this->fodec_rate,
            'declaration_due_day' => (int) $this->declaration_due_day,
            'recette_name' => $this->recette_name,
            'recette_code' => $this->recette_code,
            'late_penalty_monthly_rate' => (string) $this->late_penalty_monthly_rate,
            'late_penalty_fixed_rate' => (string) $this->late_penalty_fixed_rate,
            'late_penalty_fixed_after_days' => (int) $this->late_penalty_fixed_after_days,
            'corporate_tax_rate' => (string) $this->corporate_tax_rate,
            'einvoice_scope' => $this->einvoice_scope ?: 'off',
            'einvoice_since' => $this->einvoice_since?->toDateString(),
            'einvoice_category_ids' => $this->einvoice_category_ids ?? [],
            'cnss_employer_number' => $this->cnss_employer_number,
            'cnss_operating_code' => $this->cnss_operating_code,
            'late_interest_rate' => (string) $this->late_interest_rate,
            'dunning_days' => $this->dunning_days ?? [7, 30, 60],
            'dunning_repeat_days' => (int) $this->dunning_repeat_days,
            'sms_gateway_url' => $this->sms_gateway_url,
            'cheque_cnp_working_days' => (int) $this->cheque_cnp_working_days,
            'cheque_regularisation_months' => (int) $this->cheque_regularisation_months,
            'minimum_tax_rate' => (string) $this->minimum_tax_rate,
            'minimum_tax_floor' => (string) $this->minimum_tax_floor,
            'css_company_rate' => (string) $this->css_company_rate,
            'css_company_minimum' => (string) $this->css_company_minimum,
            'provisional_installment_rate' => (string) $this->provisional_installment_rate,
            'fiscal_year_start_month' => $this->fiscal_year_start_month,
            'currency' => $this->currency,
            'currency_decimals' => $this->currency_decimals,
            'locale' => $this->locale,
            'invoice_number_format' => $this->invoice_number_format,
            'default_payment_terms_days' => $this->default_payment_terms_days,
            'late_payment_grace_days' => $this->late_payment_grace_days,
            'enforce_legal_validation' => $this->enforce_legal_validation,
        ];
    }
}
