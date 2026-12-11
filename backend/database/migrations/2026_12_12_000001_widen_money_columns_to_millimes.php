<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Tunisian dinar has 1000 millimes, so money needs 3 decimals.
 *
 * Treasury, payroll and payment tables were already created with scale 3.
 * Sales, purchases, documents, POS, assets, subscriptions and the journal
 * were created with scale 2, which silently rounded amounts such as 0.125.
 * This migration widens every one of those money and unit price columns to
 * scale 3 and adds one integer digit, so no existing value can overflow.
 * Existing values are kept as they are (2 decimals fit in 3).
 */
return new class extends Migration
{
    /** table => [column => [old precision, nullable, default]] */
    private const COLUMNS = [
        'products' => ['cost_price' => [12, false, 0], 'sale_price' => [12, false, 0]],
        'sales' => ['total_amount' => [14, false, 0]],
        'sale_lines' => ['unit_price' => [12, false, null]],
        'purchase_orders' => ['total_amount' => [14, false, 0]],
        'purchase_order_lines' => ['unit_price' => [12, false, null]],
        'journal_entry_lines' => ['debit' => [14, false, 0], 'credit' => [14, false, 0]],
        'credit_notes' => ['total_amount' => [14, false, 0]],
        'credit_note_lines' => ['unit_price' => [14, false, null], 'line_total' => [14, false, null]],
        'vendor_bills' => ['total_amount' => [14, false, 0]],
        'vendor_bill_lines' => ['unit_price' => [12, false, null]],
        'rfq_bids' => ['total_amount' => [14, false, 0]],
        'rfq_bid_lines' => ['unit_price' => [14, false, null]],
        'pos_sessions' => ['opening_float' => [14, false, 0], 'expected_cash' => [14, true, null], 'closing_counted' => [14, true, null]],
        'pos_orders' => ['total_amount' => [14, false, 0], 'paid_amount' => [14, false, 0], 'change_due' => [14, false, 0]],
        'pos_order_lines' => ['unit_price' => [14, false, null], 'line_total' => [14, false, null]],
        'pos_payments' => ['amount' => [14, false, null]],
        'online_payments' => ['amount' => [14, false, null]],
        'expense_claims' => ['amount' => [14, false, null]],
        'fixed_assets' => ['acquisition_cost' => [14, false, null], 'salvage_value' => [14, false, 0], 'accumulated_depreciation' => [14, false, 0]],
        'depreciation_entries' => ['amount' => [14, false, null], 'book_value_after' => [14, false, null]],
        'subscriptions' => ['amount' => [14, false, null]],
        'subscription_invoices' => ['amount' => [14, false, null]],
    ];

    public function up(): void
    {
        $this->resize(1, 3);
    }

    public function down(): void
    {
        $this->resize(0, 2);
    }

    private function resize(int $extraDigit, int $scale): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns, $extraDigit, $scale) {
                foreach ($columns as $column => [$precision, $nullable, $default]) {
                    $col = $t->decimal($column, $precision + $extraDigit, $scale);
                    if ($nullable) {
                        $col->nullable();
                    }
                    if ($default !== null) {
                        $col->default($default);
                    }
                    $col->change();
                }
            });
        }
    }
};
