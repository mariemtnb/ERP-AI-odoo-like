<?php

namespace App\Services\Liasse;

/**
 * Which line of the liasse fiscale (cas général) each account feeds.
 *
 * Accounts are matched on the longest code prefix (Tunisian chart, plus the
 * ERP's original default codes 1000/1100/1200/2000/4000/5000/6000). Lines are
 * the last three digits of the DGI codes: bilan actif F6001 (gross / depreciation
 * columns), passif F6002, état de résultat F6003.
 *
 * Accounts that may carry either balance (customers, suppliers, State, other
 * third parties, banks) go to the asset or the liability side by the sign of
 * their balance, as the NCT model requires.
 */
class LiasseMapping
{
    /** Bilan actif, gross column: prefix => line. */
    public const ASSETS = [
        // Immobilisations incorporelles
        '211' => '004', '212' => '005', '213' => '006', '214' => '007', '215' => '008', '21' => '009', '237' => '010', '2381' => '011',
        // Immobilisations corporelles
        '2283' => '020', '221' => '013', '222' => '014', '223' => '015', '224' => '016', '22' => '017', '232' => '018', '2382' => '019', '23' => '018',
        // Immobilisations financières
        '251' => '022', '25' => '022', '26' => '026', '275' => '028', '27' => '029',
        // Stocks
        '31' => '038', '32' => '039', '33' => '040', '34' => '041', '35' => '042', '37' => '043', '3' => '043', '1200' => '043',
        // Placements and liquidities
        '50' => '061', '52' => '061', '51' => '065', '53' => '065', '54' => '066', '1000' => '065',
    ];

    /** Depreciation / provision accounts: prefix => lines they reduce, in the order to fill. */
    public const CONTRA = [
        '281' => ['009', '006', '005', '004', '007', '008', '010', '011'],
        '282' => ['017', '016', '015', '014', '020', '013', '018', '019'],
        '28' => ['017', '016', '015', '014', '020', '013', '018', '019'],
        '291' => ['009', '006', '005', '004', '007', '008'],
        '292' => ['017', '016', '015', '014', '013'],
        '29' => ['022', '026', '028', '029', '023', '024', '027'],
        '39' => ['043', '038', '039', '042', '040', '041'],
        '491' => ['047', '045', '046', '049'],
        '49' => ['055', '053', '052', '051', '054'],
        '59' => ['061', '060'],
    ];

    /** Third parties and banks: prefix => [asset line if debit, passif line if credit]. */
    public const DUAL = [
        '401' => ['051', '033'], '403' => ['051', '034'], '404' => ['051', '034'], '405' => ['051', '036'], '408' => ['051', '037'], '40' => ['051', '033'], '2000' => ['051', '033'],
        '411' => ['045', '039'], '413' => ['046', '039'], '414' => ['046', '039'], '416' => ['047', '039'], '417' => ['049', '039'], '418' => ['049', '039'], '41' => ['045', '039'], '1100' => ['045', '039'],
        // Line 040 is labelled "Sociétés du groupe" twice in the DGI schema; following the asset side's order it is the staff line.
        '42' => ['052', '040'], '43' => ['053', '041'], '44' => ['053', '041'], '45' => ['054', '042'], '46' => ['055', '043'], '47' => ['056', '044'], '48' => ['057', '045'],
        '5114' => ['065', '048'], '51' => ['065', '051'], '53' => ['065', '051'], '54' => ['066', '051'], '1000' => ['065', '051'],
    ];

    /** Bilan passif (F6002): prefix => line. */
    public const LIABILITIES = [
        '10' => '002', '3000' => '002', '11' => '003', '14' => '004', '12' => '005', '13' => '005',
        '151' => '023', '153' => '025', '155' => '027', '156' => '028', '157' => '029', '15' => '030',
        '161' => '011', '162' => '012', '163' => '012', '164' => '012', '165' => '017', '167' => '014', '16' => '018', '17' => '018',
    ];

    /** État de résultat (F6003), revenue accounts (credit balance positive): prefix => line. */
    public const INCOME = [
        '701' => '007', '702' => '008', '703' => '009', '704' => '010', '705' => '011', '706' => '011', '707' => '004', '708' => '012', '70' => '004', '4000' => '004',
        '72' => '014', '73' => '016', '74' => '017', '781' => '018', '78' => '018', '79' => '019',
        '75' => '066', '76' => '066', '77' => '071',
    ];

    /** État de résultat (F6003), revenue deductions shown as positive amounts: prefix => line. */
    public const INCOME_DEDUCTIONS = ['7097' => '005', '709' => '013'];

    /** État de résultat (F6003), expense accounts (debit balance positive): prefix => line. */
    public const EXPENSES = [
        '601' => '030', '602' => '031', '6031' => '034', '6032' => '035', '6037' => '028', '603' => '028',
        '604' => '054', '605' => '055', '606' => '056', '607' => '026', '608' => '026', '5000' => '026',
        '61' => '057', '62' => '058', '63' => '059', '654' => '059', '6000' => '059',
        '640' => '037', '641' => '037', '642' => '038', '643' => '039', '644' => '040', '645' => '041', '646' => '042', '647' => '043', '64' => '045',
        '65' => '063', '66' => '060', '67' => '083',
        '6811' => '047', '6812' => '048', '6815' => '049', '6816' => '050', '6817' => '051', '681' => '047', '686' => '064', '68' => '047',
        '691' => '078', '69' => '078',
    ];

    /** Purchase discounts obtained (positive, subtracted): prefix => line. */
    public const EXPENSE_DEDUCTIONS = ['6097' => '027', '6091' => '032', '6092' => '033', '609' => '027'];

    /** The value of the longest matching prefix, or null. */
    public static function match(string $code, array $map): mixed
    {
        for ($n = strlen($code); $n >= 1; $n--) {
            $p = substr($code, 0, $n);
            if (array_key_exists($p, $map)) {
                return $map[$p];
            }
        }

        return null;
    }
}
