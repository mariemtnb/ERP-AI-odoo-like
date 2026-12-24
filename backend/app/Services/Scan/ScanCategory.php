<?php

namespace App\Services\Scan;

use App\Support\AccountMap;

/**
 * What a paper is about, and the account it goes to (through the account
 * mappings, so the accountant can re-point any of them).
 */
class ScanCategory
{
    /** category => [account mapping, TVA deducted unless someone says otherwise] */
    public const ALL = [
        'electricity_gas' => ['expense_electricity_gas', true],
        'water' => ['expense_water', true],
        'telecom' => ['expense_telecom', true],
        'rent' => ['expense_rent', true],
        'insurance' => ['expense_insurance', true],
        // Depends on the vehicle (passenger cars give no deduction): off until someone ticks it.
        'fuel' => ['expense_fuel', false],
        'office_supplies' => ['expense_office_supplies', true],
        'small_equipment' => ['expense_small_equipment', true],
        'maintenance' => ['expense_maintenance', true],
        'fees' => ['expense_fees', true],
        'transport' => ['expense_transport', true],
        'travel' => ['expense_travel', false],
        'restaurant' => ['expense_restaurant', false],
        'advertising' => ['expense_advertising', true],
        'postage' => ['expense_postage', true],
        'bank_fees' => ['bank_fees', true],
        'taxes' => ['expense_taxes', false],
        'other' => ['expense_other', true],
    ];

    public static function account(string $category): string
    {
        return AccountMap::code(self::ALL[$category][0]);
    }

    public static function deductible(?string $category): bool
    {
        return self::ALL[$category][1] ?? true;
    }
}
