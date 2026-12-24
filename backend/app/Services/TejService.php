<?php

namespace App\Services;

use App\Exceptions\InvalidTransition;
use App\Models\CompanyProfile;
use App\Models\Payment;
use App\Models\Supplier;
use App\Models\TejDeclaration;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\WithholdingRate;
use App\Support\Money;
use Carbon\Carbon;
use DOMDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * TEJ — retenue certificates filed on tej.finances.gov.tn.
 *
 * Since 1 January 2026 a retenue certificate only counts if it is issued on
 * TEJ; one issued outside it costs a fine of 30 % of the tax withheld, at
 * least 50 TND per certificate. Certificates of the payments of a month are
 * due by the end of the following month.
 *
 * The file follows the DGI cahier des charges (TEJ-CCT-RS V2.0, June 2024)
 * and is checked against the official schema TEJDeclarationRS_v1.0.xsd and
 * its two included code lists, copied unmodified into resources/tej.
 *
 * One certificate per outbound payment with a retenue. Its operations are
 * the paid amount split by TVA rate of the vendor bill it settles (the
 * payment's share of the bill); all amounts are integers in millimes.
 */
class TejService
{
    public const SCHEMA = 'TEJDeclarationRS_v1.0.xsd';

    /** Fine for a certificate not issued on TEJ: 30 %, at least 50 TND. */
    public const FINE_RATE = 30.0;

    public const FINE_MINIMUM = 50.0;

    /** Readable text of each issue code, for error messages (the screen translates the codes). */
    public const ISSUES = [
        'company_mf' => 'matricule fiscal de la société incomplet (Localisation)',
        'no_supplier' => 'paiement sans fournisseur',
        'operation_code' => 'code opération TEJ manquant (type de retenue ou fournisseur)',
        'supplier_mf' => 'matricule fiscal du fournisseur incomplet',
        'cin' => 'CIN invalide (8 chiffres)',
        'birth_date' => 'date de naissance manquante',
        'id_number' => 'numéro d’identifiant manquant',
        'country' => 'pays manquant',
        'id_type' => 'type d’identifiant inconnu',
        'address' => 'adresse manquante',
        'email' => 'e-mail manquant ou invalide',
        'phone' => 'téléphone manquant',
    ];

    private const EMAIL = '/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/';

    // ---------------------------------------------------------------- reading

    /** Outbound payments of a month that withheld tax (the certificates). */
    public static function payments(int $year, int $month): Collection
    {
        $from = Carbon::create($year, $month, 1);

        return Payment::with(['supplier', 'tejDeclaration'])
            ->where('direction', Payment::DIRECTION_OUT)
            ->where('withholding_amount', '>', 0)
            ->whereBetween('payment_date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->orderBy('payment_date')->orderBy('id')
            ->get();
    }

    /** Where a payment's certificate stands on TEJ. */
    public static function state(Payment $p): string
    {
        if ($p->tej_cancelled) {
            return 'cancelled';
        }
        $d = $p->tejDeclaration;
        if (! $d) {
            return 'pending';
        }

        return $d->status === TejDeclaration::FILED ? 'filed' : 'in_draft';
    }

    /** Fine at risk for certificates not on TEJ. */
    public static function fine(iterable $payments): float
    {
        $total = 0.0;
        foreach ($payments as $p) {
            $total += max(self::FINE_MINIMUM, (float) $p->withholding_amount * self::FINE_RATE / 100);
        }

        return round($total, Money::SCALE);
    }

    /** Last day to issue the certificates of a month on TEJ. */
    public static function deadline(int $year, int $month): Carbon
    {
        return Carbon::create($year, $month, 1)->addMonthNoOverflow()->endOfMonth()->startOfDay();
    }

    /**
     * One month: each certificate with its data problems and amounts, and
     * the files already built for it.
     */
    public static function month(int $year, int $month): array
    {
        $company = self::declarantIssues();
        $rows = self::payments($year, $month)->map(function (Payment $p) {
            $issues = self::issues($p);

            return [
                'payment_id' => $p->id,
                'payment_number' => $p->number,
                'certificate_number' => $p->certificate_number,
                'date' => $p->payment_date?->format('Y-m-d'),
                'supplier_id' => $p->supplier_id,
                'supplier_name' => $p->supplier?->name,
                'operation_code' => self::operationCode($p),
                'gross' => round((float) $p->amount + (float) $p->withholding_amount, Money::SCALE),
                'withholding' => round((float) $p->withholding_amount, Money::SCALE),
                'state' => self::state($p),
                'tej_number' => $p->tej_number,
                'declaration_id' => $p->tej_declaration_id,
                'issues' => $issues,
                'operations' => $issues ? [] : self::operations($p),
            ];
        })->values();

        $pending = $rows->where('state', 'pending');
        $deadline = self::deadline($year, $month);

        return [
            'year' => $year,
            'month' => $month,
            'deadline' => $deadline->toDateString(),
            'late' => now()->startOfDay()->gt($deadline) && $pending->isNotEmpty(),
            'company_issues' => $company,
            'rows' => $rows->all(),
            'counts' => [
                'total' => $rows->count(),
                'pending' => $pending->count(),
                'in_draft' => $rows->where('state', 'in_draft')->count(),
                'filed' => $rows->where('state', 'filed')->count(),
                'with_issues' => $rows->filter(fn ($r) => $r['issues'])->count(),
            ],
            'total_withholding' => round($rows->sum('withholding'), Money::SCALE),
            'fine_at_risk' => self::fine(self::payments($year, $month)->filter(fn ($p) => self::state($p) === 'pending')),
            'declarations' => TejDeclaration::where('year', $year)->where('month', $month)
                ->orderBy('id')->get()->map->toApi()->all(),
        ];
    }

    /** The twelve months of a year at a glance. */
    public static function year(int $year): array
    {
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $payments = self::payments($year, $m);
            $pending = $payments->filter(fn ($p) => self::state($p) === 'pending');
            $deadline = self::deadline($year, $m);
            $out[] = [
                'month' => $m,
                'period' => sprintf('%04d-%02d', $year, $m),
                'deadline' => $deadline->toDateString(),
                'total' => $payments->count(),
                'pending' => $pending->count(),
                'filed' => $payments->filter(fn ($p) => self::state($p) === 'filed')->count(),
                'withholding' => round($payments->sum(fn ($p) => (float) $p->withholding_amount), Money::SCALE),
                'late' => $pending->isNotEmpty() && now()->startOfDay()->gt($deadline),
                'fine_at_risk' => self::fine($pending),
            ];
        }

        return ['year' => $year, 'months' => $out];
    }

    // ---------------------------------------------------------------- checks

    /** @return string[] codes of what the company misses to be the declarant */
    public static function declarantIssues(): array
    {
        return self::declarant() ? [] : ['company_mf'];
    }

    /** @return string[] codes of what blocks this certificate (see ISSUES) */
    public static function issues(Payment $p): array
    {
        $s = $p->supplier;
        if (! $s) {
            return ['no_supplier'];
        }

        $out = [];
        if (! self::operationCode($p)) {
            $out[] = 'operation_code';
        }
        switch ($s->tej_id_type) {
            case 'mf':
                if (! EmployerDeclarationService::parseTaxId($s->tax_id)) {
                    $out[] = 'supplier_mf';
                }
                break;
            case 'cin':
                if (! preg_match('/^\d{8}$/', (string) $s->tej_id_number)) {
                    $out[] = 'cin';
                }
                if (! $s->birth_date) {
                    $out[] = 'birth_date';
                }
                break;
            case 'passport':
            case 'residence':
                if (trim((string) $s->tej_id_number) === '') {
                    $out[] = 'id_number';
                }
                if (! $s->birth_date) {
                    $out[] = 'birth_date';
                }
                if (strlen((string) $s->country) !== 2) {
                    $out[] = 'country';
                }
                break;
            case 'other':
                if (trim((string) $s->tej_id_number) === '') {
                    $out[] = 'id_number';
                }
                if (strlen((string) $s->country) !== 2) {
                    $out[] = 'country';
                }
                break;
            default:
                $out[] = 'id_type';
        }
        if (trim((string) $s->address) === '') {
            $out[] = 'address';
        }
        if (! preg_match(self::EMAIL, (string) $s->email)) {
            $out[] = 'email';
        }
        if (trim((string) $s->phone) === '') {
            $out[] = 'phone';
        }

        return $out;
    }

    public static function operationCode(Payment $p): ?string
    {
        $code = $p->supplier?->tej_operation_code;
        if ($code) {
            return $code;
        }
        if (! $p->withholding_code) {
            return null;
        }

        return WithholdingRate::where('code', $p->withholding_code)->value('tej_operation_code') ?: null;
    }

    // ---------------------------------------------------------------- amounts

    /**
     * The certificate's operations: the gross paid split by TVA rate of the
     * bill it settles, in millimes. The parts add up exactly to the payment
     * (the rounding difference goes to the largest part).
     *
     * @return array<int,array{rate_vat: float, ht: int, tva: int, ttc: int, rs: int, net: int, year: string}>
     */
    public static function operations(Payment $p): array
    {
        $grossM = self::millimes((float) $p->amount + (float) $p->withholding_amount);
        $rsM = self::millimes((float) $p->withholding_amount);
        $year = $p->payment_date?->format('Y') ?? now()->format('Y');

        // Shares by TVA rate: [rate => [ttc, tva]] from the bill, else all TTC at 0 %.
        $shares = [];
        $bill = $p->reference_type === 'vendor_bill' && $p->reference_id
            ? VendorBill::with('lines')->find($p->reference_id) : null;
        if ($bill && $bill->lines->isNotEmpty() && (float) $bill->total_amount > 0) {
            $year = $bill->bill_date?->format('Y') ?? $year;
            foreach ($bill->lines as $l) {
                $r = (string) (float) $l->tax_rate;
                $shares[$r][0] = ($shares[$r][0] ?? 0) + $l->subtotal();
                $shares[$r][1] = ($shares[$r][1] ?? 0) + $l->vatAmount();
            }
        } else {
            $shares['0'] = [1.0, 0.0];
        }

        $base = array_sum(array_column($shares, 0));
        $rates = array_keys($shares);
        // Largest share last, so it absorbs the rounding.
        usort($rates, fn ($a, $b) => $shares[$a][0] <=> $shares[$b][0]);

        $ops = [];
        $ttcLeft = $grossM;
        $rsLeft = $rsM;
        foreach ($rates as $i => $r) {
            [$ttcShare, $vatShare] = $shares[$r];
            $last = $i === count($rates) - 1;
            $ttc = $last ? $ttcLeft : (int) round($grossM * $ttcShare / $base);
            $rs = $last ? $rsLeft : (int) round($rsM * $ttcShare / $base);
            $tva = $ttcShare > 0 ? (int) round($ttc * $vatShare / $ttcShare) : 0;
            $ttcLeft -= $ttc;
            $rsLeft -= $rs;
            $ops[] = [
                'rate_vat' => (float) $r,
                'ht' => $ttc - $tva,
                'tva' => $tva,
                'ttc' => $ttc,
                'rs' => $rs,
                'net' => $ttc - $rs,
                'year' => (string) $year,
            ];
        }

        return array_values(array_filter($ops, fn ($o) => $o['ttc'] !== 0 || $o['rs'] !== 0));
    }

    private static function millimes(float $tnd): int
    {
        return (int) round($tnd * 1000);
    }

    // ---------------------------------------------------------------- the file

    /** [7 digits + clé, PM|PP] of the company, or null if incomplete. */
    private static function declarant(): ?array
    {
        $p = CompanyProfile::current();
        $mf = EmployerDeclarationService::parseTaxId(($p->tax_id ?? '').($p->vat_code ?? '').($p->category_code ?? '').($p->establishment_code ?? ''));

        return $mf ? [$mf[0].$mf[1], $mf[2] === 'M' ? 'PM' : 'PP'] : null;
    }

    public static function filename(int $year, int $month, int $act): string
    {
        $d = self::declarant();
        if (! $d) {
            throw new InvalidTransition('TEJ: '.self::ISSUES['company_mf'].'.');
        }

        return sprintf('%s-%04d-%02d-%d.xml', $d[0], $year, $month, $act);
    }

    /**
     * Build the XML of a file.
     *
     * @param  Collection<int,Payment>  $add     new certificates
     * @param  Collection<int,Payment>  $modify  certificates replacing those already filed (act 1 only)
     * @param  Collection<int,Payment>  $cancel  certificates to cancel (act 1 only)
     */
    public static function build(int $year, int $month, int $act, Collection $add, Collection $modify, Collection $cancel): string
    {
        $d = self::declarant();
        if (! $d) {
            throw new InvalidTransition('TEJ: '.self::ISSUES['company_mf'].'.');
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('DeclarationsRS'));
        $root->setAttribute('VersionSchema', '1.0');

        $decl = self::el($doc, $root, 'Declarant');
        self::el($doc, $decl, 'TypeIdentifiant', '1');
        self::el($doc, $decl, 'Identifiant', $d[0]);
        self::el($doc, $decl, 'CategorieContribuable', $d[1]);

        $ref = self::el($doc, $root, 'ReferenceDeclaration');
        self::el($doc, $ref, 'ActeDepot', (string) $act);
        self::el($doc, $ref, 'AnneeDepot', sprintf('%04d', $year));
        self::el($doc, $ref, 'MoisDepot', sprintf('%02d', $month));

        if ($add->isNotEmpty()) {
            $block = self::el($doc, $root, 'AjouterCertificats');
            foreach ($add as $p) {
                self::certificate($doc, $block, $p);
            }
        }
        if ($modify->isNotEmpty()) {
            $block = self::el($doc, $root, 'ModifierCertificats');
            foreach ($modify as $p) {
                self::certificate($doc, $block, $p);
            }
        }
        if ($cancel->isNotEmpty()) {
            $block = self::el($doc, $root, 'AnnulerCertificats');
            foreach ($cancel as $p) {
                $c = self::el($doc, $block, 'Certificat');
                self::el($doc, $c, 'Ref_certif_chez_declarant', $p->certificate_number);
            }
        }

        return $doc->saveXML();
    }

    private static function certificate(DOMDocument $doc, \DOMElement $parent, Payment $p): void
    {
        $s = $p->supplier;
        $c = self::el($doc, $parent, 'Certificat');

        $b = self::el($doc, $c, 'Beneficiaire');
        $id = self::el($doc, self::el($doc, $b, 'IdTaxpayer'), match ($s->tej_id_type) {
            'cin' => 'CIN',
            'passport' => 'Passeport',
            'residence' => 'CarteSejour',
            'other' => 'AutreIdentifiantFiscal',
            default => 'MatriculeFiscal',
        });
        $birth = $s->birth_date?->format('d/m/Y');
        switch ($s->tej_id_type) {
            case 'cin':
                self::el($doc, $id, 'TypeIdentifiant', '2');
                self::el($doc, $id, 'Identifiant', $s->tej_id_number);
                self::el($doc, $id, 'DateNaissance', $birth);
                self::el($doc, $id, 'CategorieContribuable', 'PP');
                break;
            case 'passport':
            case 'residence':
                self::el($doc, $id, 'TypeIdentifiant', $s->tej_id_type === 'passport' ? '3' : '4');
                self::el($doc, $id, 'Identifiant', $s->tej_id_number);
                self::el($doc, $id, 'DateNaissance', $birth);
                self::el($doc, $id, 'Pays', strtoupper($s->country));
                self::el($doc, $id, 'CategorieContribuable', 'PP');
                break;
            case 'other':
                self::el($doc, $id, 'TypeIdentifiant', '5');
                self::el($doc, $id, 'Identifiant', $s->tej_id_number);
                self::el($doc, $id, 'Pays', strtoupper($s->country));
                self::el($doc, $id, 'CategorieContribuable', 'PM');
                break;
            default:
                $mf = EmployerDeclarationService::parseTaxId($s->tax_id);
                self::el($doc, $id, 'TypeIdentifiant', '1');
                self::el($doc, $id, 'Identifiant', $mf[0].$mf[1]);
                self::el($doc, $id, 'CategorieContribuable', $mf[2] === 'M' ? 'PM' : 'PP');
        }
        self::el($doc, $b, 'Resident', $s->is_resident ? '1' : '0');
        self::el($doc, $b, 'NometprenonOuRaisonsociale', $s->name);
        self::el($doc, $b, 'Adresse', $s->address);
        if (trim((string) $s->activity) !== '') {
            self::el($doc, $b, 'Activite', $s->activity);
        }
        $contact = self::el($doc, $b, 'InfosContact');
        self::el($doc, $contact, 'AdresseMail', $s->email);
        self::el($doc, $contact, 'NumTel', $s->phone);

        self::el($doc, $c, 'DatePayement', $p->payment_date->format('d/m/Y'));
        self::el($doc, $c, 'Ref_certif_chez_declarant', $p->certificate_number);

        $ops = self::operations($p);
        $code = self::operationCode($p);
        $list = self::el($doc, $c, 'ListeOperations');
        foreach ($ops as $o) {
            $op = self::el($doc, $list, 'Operation');
            $op->setAttribute('IdTypeOperation', $code);
            self::el($doc, $op, 'AnneeFacturation', $o['year']);
            self::el($doc, $op, 'CNPC', '0');
            self::el($doc, $op, 'P_Charge', '0');
            self::el($doc, $op, 'MontantHT', (string) $o['ht']);
            self::el($doc, $op, 'TauxRS', number_format((float) $p->withholding_rate, 2, '.', ''));
            if ($o['rate_vat'] > 0) {
                self::el($doc, $op, 'TauxTVA', number_format($o['rate_vat'], 2, '.', ''));
                self::el($doc, $op, 'MontantTVA', (string) $o['tva']);
            }
            self::el($doc, $op, 'MontantTTC', (string) $o['ttc']);
            self::el($doc, $op, 'MontantRS', (string) $o['rs']);
            self::el($doc, $op, 'MontantNetServi', (string) $o['net']);
        }

        $t = self::el($doc, $c, 'TotalPayement');
        self::el($doc, $t, 'TotalMontantHT', (string) array_sum(array_column($ops, 'ht')));
        self::el($doc, $t, 'TotalMontantTVA', (string) array_sum(array_column($ops, 'tva')));
        self::el($doc, $t, 'TotalMontantTTC', (string) array_sum(array_column($ops, 'ttc')));
        self::el($doc, $t, 'TotalMontantRS', (string) array_sum(array_column($ops, 'rs')));
        self::el($doc, $t, 'TotalMontantNetServi', (string) array_sum(array_column($ops, 'net')));
    }

    private static function el(DOMDocument $doc, \DOMNode $parent, string $name, ?string $text = null): \DOMElement
    {
        $e = $doc->createElement($name);
        if ($text !== null) {
            $e->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($e);

        return $e;
    }

    /**
     * The official schema, ready for libxml.
     *
     * resources/tej holds the DGI files unmodified. The published currency
     * list (TEJISOPaysDevises.xsd) closes one enumeration twice (after IDR),
     * which makes it unreadable as XML; a copy with only that duplicate tag
     * removed is written to the temp folder and used instead. Any other
     * difference fails loudly rather than being patched silently.
     */
    public static function schemaPath(): string
    {
        $src = resource_path('tej');
        $files = ['TEJDeclarationRS_v1.0.xsd', 'TEJISOPaysDevises.xsd', 'TEJRSCodesOperations_v1.0.xsd'];
        $hash = substr(sha1(implode('', array_map(fn ($f) => sha1_file("{$src}/{$f}"), $files))), 0, 12);
        $dir = sys_get_temp_dir()."/tej-xsd-{$hash}";
        if (! is_file("{$dir}/".self::SCHEMA)) {
            @mkdir($dir, 0775, true);
            foreach ($files as $f) {
                $xsd = file_get_contents("{$src}/{$f}");
                if ($f === 'TEJISOPaysDevises.xsd') {
                    $xsd = preg_replace('#(</xs:enumeration>)(\s*)</xs:enumeration>#', '$1', $xsd, 1, $fixed);
                    $check = new DOMDocument;
                    if ($fixed !== 1 || ! @$check->loadXML($xsd)) {
                        throw new \RuntimeException('TEJISOPaysDevises.xsd changed: review the repair in TejService::schemaPath().');
                    }
                }
                file_put_contents("{$dir}/{$f}", $xsd);
            }
        }

        return "{$dir}/".self::SCHEMA;
    }

    /** @return string[] schema errors (empty when valid) */
    public static function validate(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $errors = [];
        $doc = new DOMDocument;
        if (! $doc->loadXML($xml, LIBXML_NONET)) {
            $errors[] = 'XML illisible.';
        } elseif (! $doc->schemaValidate(self::schemaPath())) {
            foreach (libxml_get_errors() as $e) {
                $errors[] = trim($e->message).' (ligne '.$e->line.')';
            }
            $errors = $errors ?: ['Fichier non conforme au schéma TEJ.'];
        }
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $errors;
    }

    // ---------------------------------------------------------------- workflow

    /**
     * Build a file for a month.
     *
     * Initial (act 0): every pending certificate of the month. Refused if one
     * was already filed: corrections go in a rectificative.
     * Rectificative (act 1): pending certificates are added; `modify` lists
     * filed certificates to send again (their data changed); `cancel` lists
     * filed certificates to cancel.
     */
    public static function create(int $year, int $month, int $act, array $modifyIds, array $cancelIds, User $user): TejDeclaration
    {
        if (! in_array($act, [0, 1], true)) {
            throw new InvalidTransition('Acte de dépôt : 0 (initial) ou 1 (rectificatif).');
        }
        if (TejDeclaration::where('year', $year)->where('month', $month)->where('status', TejDeclaration::DRAFT)->exists()) {
            throw new InvalidTransition('A draft file already exists for this month: file it or delete it first.');
        }
        $filedBefore = TejDeclaration::where('year', $year)->where('month', $month)->where('status', TejDeclaration::FILED)->exists();
        if ($act === 0 && $filedBefore) {
            throw new InvalidTransition('This month was already filed on TEJ: build a rectificative file (act 1).');
        }
        if ($act === 1 && ! $filedBefore) {
            throw new InvalidTransition('Nothing was filed for this month yet: build the initial file (act 0).');
        }
        if ($act === 0 && ($modifyIds || $cancelIds)) {
            throw new InvalidTransition('Modifications and cancellations only go in a rectificative file.');
        }

        $all = self::payments($year, $month);
        $add = $all->filter(fn ($p) => self::state($p) === 'pending')->values();
        $modify = $all->whereIn('id', $modifyIds)->values();
        $cancel = $all->whereIn('id', $cancelIds)->values();
        foreach ($modify->concat($cancel) as $p) {
            if (self::state($p) !== 'filed') {
                throw new InvalidTransition("Certificate {$p->certificate_number} is not filed on TEJ: it cannot be modified or cancelled.");
            }
        }
        if ($modify->pluck('id')->intersect($cancel->pluck('id'))->isNotEmpty()) {
            throw new InvalidTransition('A certificate cannot be both modified and cancelled.');
        }
        if ($add->isEmpty() && $modify->isEmpty() && $cancel->isEmpty()) {
            throw new InvalidTransition('No certificate to file for this month.');
        }

        $problems = [];
        foreach ($add->concat($modify) as $p) {
            foreach (self::issues($p) as $i) {
                $problems[] = "{$p->certificate_number} : ".self::ISSUES[$i].'.';
            }
        }
        if ($problems) {
            throw new InvalidTransition('Complete the missing data first — '.implode(' ', $problems));
        }

        $xml = self::build($year, $month, $act, $add, $modify, $cancel);
        $errors = self::validate($xml);
        if ($errors) {
            throw new InvalidTransition('The file does not match the TEJ schema: '.implode(' ', array_slice($errors, 0, 5)));
        }

        return DB::transaction(function () use ($year, $month, $act, $add, $modify, $cancel, $xml, $user) {
            $d = TejDeclaration::create([
                'year' => $year, 'month' => $month, 'act' => $act,
                'filename' => self::filename($year, $month, $act),
                'xml' => $xml,
                'added_count' => $add->count(),
                'modified_count' => $modify->count(),
                'cancelled_count' => $cancel->count(),
                'total_withholding' => round($add->concat($modify)->sum(fn ($p) => (float) $p->withholding_amount), Money::SCALE),
                'created_by' => $user->id,
            ]);
            // Added and modified certificates now point to this file; cancelled ones stay on theirs until it is filed.
            Payment::whereIn('id', $add->concat($modify)->pluck('id'))->update(['tej_declaration_id' => $d->id]);

            return $d;
        });
    }

    /** Mark a file as deposited on TEJ. */
    public static function markFiled(TejDeclaration $d, string $date, string $reference, User $user): TejDeclaration
    {
        if ($d->status !== TejDeclaration::DRAFT) {
            throw new InvalidTransition('This file is already filed.');
        }

        return DB::transaction(function () use ($d, $date, $reference, $user) {
            $d->update(['status' => TejDeclaration::FILED, 'filed_at' => $date,
                'filed_reference' => $reference, 'filed_by' => $user->id]);
            // Cancellations take effect once TEJ has the file.
            $refs = self::cancelledRefs($d->xml);
            if ($refs) {
                Payment::where('direction', Payment::DIRECTION_OUT)->whereIn('certificate_number', $refs)
                    ->update(['tej_cancelled' => true]);
            }

            return $d->fresh();
        });
    }

    /** Delete a draft file; its certificates go back to pending (or to their filed file). */
    public static function deleteDraft(TejDeclaration $d): void
    {
        if ($d->status !== TejDeclaration::DRAFT) {
            throw new InvalidTransition('A filed TEJ file is kept: correct it with a rectificative file.');
        }
        DB::transaction(function () use ($d) {
            $previous = TejDeclaration::where('year', $d->year)->where('month', $d->month)
                ->where('status', TejDeclaration::FILED)->orderByDesc('id')->get();
            foreach (Payment::where('tej_declaration_id', $d->id)->get() as $p) {
                // A modified certificate goes back to the filed file that carried it before.
                $back = $previous->first(fn ($f) => in_array($p->certificate_number, self::certificateRefs($f->xml), true));
                $p->update(['tej_declaration_id' => $back?->id]);
            }
            $d->delete();
        });
    }

    /** @return string[] certificate references added or modified by a file */
    private static function certificateRefs(string $xml): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $out = [];
        foreach (['AjouterCertificats', 'ModifierCertificats'] as $block) {
            foreach ($doc->getElementsByTagName($block) as $b) {
                foreach ($b->getElementsByTagName('Ref_certif_chez_declarant') as $r) {
                    $out[] = $r->textContent;
                }
            }
        }

        return $out;
    }

    /** @return string[] certificate references cancelled by a file */
    private static function cancelledRefs(string $xml): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $out = [];
        foreach ($doc->getElementsByTagName('AnnulerCertificats') as $b) {
            foreach ($b->getElementsByTagName('Ref_certif_chez_declarant') as $r) {
                $out[] = $r->textContent;
            }
        }

        return $out;
    }

    /** Record the number TEJ gave a certificate (printed on the certificate). */
    public static function setNumber(Payment $p, string $number): Payment
    {
        if ($p->direction !== Payment::DIRECTION_OUT || (float) $p->withholding_amount <= 0) {
            throw new InvalidTransition('No retenue was withheld on this payment.');
        }
        $p->update(['tej_number' => trim($number)]);

        return $p->fresh();
    }

    /**
     * Fiscal calendar: the TEJ deadline of month M covers the payments of
     * M−1. Done when none of them is still pending.
     *
     * @return array{done: bool, count: int, pending: int, amount: float, fine: float, filed_at: ?string, reference: string}
     */
    public static function calendarStatus(string $period): array
    {
        [$y, $m] = array_map('intval', explode('-', $period));
        $payments = self::payments($y, $m);
        $pending = $payments->filter(fn ($p) => self::state($p) === 'pending');
        $last = TejDeclaration::where('year', $y)->where('month', $m)->where('status', TejDeclaration::FILED)
            ->orderByDesc('filed_at')->first();

        return [
            'done' => $pending->isEmpty(),
            'count' => $payments->count(),
            'pending' => $pending->count(),
            'amount' => round($pending->sum(fn ($p) => (float) $p->withholding_amount), Money::SCALE),
            'fine' => self::fine($pending),
            'filed_at' => $last?->filed_at?->format('Y-m-d'),
            'reference' => $last?->filed_reference ?? '',
        ];
    }
}
