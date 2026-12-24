<?php

namespace App\Services\Scan;

use App\Exceptions\InvalidTransition;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\DocumentScan;
use App\Models\Journal;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Payment;
use App\Models\ReconciliationMatch;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorBill;
use App\Models\VendorBillLine;
use App\Services\AccountingService;
use App\Services\DocumentService;
use App\Services\PaymentService;
use App\Services\TaxDeclarationService;
use App\Services\VendorBillService;
use App\Support\AccountMap;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * From a photo or PDF to the books: store, read, book (a supplier bill, its
 * entry, its payment when the paper proves it), and undo.
 */
class DocumentScanService
{
    private const MAX_ATTEMPTS = 2;

    /** A reading that has not answered after this long is taken again. */
    private const STALE_MINUTES = 15;

    public static function store(UploadedFile $file, User $user): DocumentScan
    {
        $hash = hash_file('sha256', $file->getRealPath());
        if ($seen = DocumentScan::where('sha256', $hash)->first()) {
            throw new InvalidTransition("This file was already scanned (paper {$seen->id}, {$seen->filename}).");
        }

        return DocumentScan::create([
            'path' => $file->store('scans/'.now()->format('Y-m'), 'local'),
            'filename' => mb_substr($file->getClientOriginalName(), 0, 200),
            'mime' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'sha256' => $hash,
            'created_by' => $user->id,
        ]);
    }

    /** Read the papers that are waiting (run by the scheduler). Returns how many. */
    public static function processWaiting(int $limit = 20): int
    {
        for ($n = 0; $n < $limit; $n++) {
            $scan = DocumentScan::where('status', DocumentScan::READING)
                ->where(fn ($q) => $q->whereNull('started_at')->orWhere('started_at', '<', now()->subMinutes(self::STALE_MINUTES)))
                ->orderBy('id')->first();
            // Claim it: another worker may have taken it in between.
            if (! $scan || ! DocumentScan::whereKey($scan->id)->where('attempts', $scan->attempts)->where('status', DocumentScan::READING)
                ->update(['started_at' => now(), 'attempts' => $scan->attempts + 1])) {
                break;
            }
            self::read($scan->refresh());
        }

        return $n;
    }

    /** Read one paper, and book it when nothing is in doubt. */
    public static function read(DocumentScan $scan): DocumentScan
    {
        $reading = null;
        $note = '';
        if ($scan->attempts <= self::MAX_ATTEMPTS) {
            try {
                $response = Http::connectTimeout(5)->timeout((float) env('AI_TIMEOUT', 600))->withToken('document-scan')
                    ->attach('file', (string) Storage::disk('local')->get($scan->path), 'paper')
                    ->post(rtrim(env('AI_SERVICE_URL', 'http://ai-service:8001'), '/').'/read-document');
                if ($response->successful()) {
                    $reading = $response->json();
                } else {
                    $detail = $response->json('detail');
                    $note = is_string($detail) ? $detail : "HTTP {$response->status()}";
                }
            } catch (\Throwable $e) {
                report($e);
                $note = 'The reading service did not answer.';
            }
        }

        return self::interpret($scan, $reading, $note);
    }

    public static function interpret(DocumentScan $scan, ?array $reading, string $note = ''): DocumentScan
    {
        $ai = is_array($reading['ai'] ?? null) ? $reading['ai'] : null;
        // PostgreSQL text takes no NUL byte.
        $text = str_replace("\0", '', (string) ($reading['text'] ?? ''));
        if (trim($text) === '' && ! $ai) {
            $scan->update(['status' => DocumentScan::REVIEW, 'issues' => ['unreadable'], 'note' => mb_substr($note, 0, 300)]);

            return $scan;
        }

        ['data' => $data, 'issues' => $issues] = ScanInterpreter::interpret(['text' => $text] + $reading);
        $scan->update([
            'status' => DocumentScan::REVIEW, 'text' => $text, 'reading' => $ai, 'data' => $data, 'issues' => $issues,
            'supplier_id' => $data['supplier_id'], 'note' => $ai ? '' : 'The AI model did not answer: read with the text rules only.',
        ]);

        if ($issues === [] && CompanyProfile::current()->scan_auto_post && $scan->creator) {
            try {
                self::book($scan, $data, $scan->creator, true);
            } catch (\Throwable $e) {
                // Whatever refuses it (closed month, unmapped account…), a person decides.
                $known = $e instanceof InvalidTransition || $e instanceof \App\Exceptions\UnbalancedEntry;
                $known || report($e);
                $scan->refresh()->update(['issues' => ['refused'], 'note' => $known ? mb_substr($e->getMessage(), 0, 300) : '']);
            }
        }

        return $scan->refresh();
    }

    /**
     * Book a paper with the given (read or corrected) data.
     *
     * expense      : Dr expense / Dr deductible TVA / Cr supplier
     * order billed : the receipt already posted the goods; only the timbre is new
     * paid         : Dr supplier / Cr cash or bank, on this bill or the one it settles
     */
    public static function book(DocumentScan $scan, array $d, User $user, bool $auto = false): DocumentScan
    {
        return DB::transaction(function () use ($scan, $d, $user, $auto) {
            $scan = DocumentScan::whereKey($scan->id)->lockForUpdate()->firstOrFail();
            if ($scan->status !== DocumentScan::REVIEW) {
                throw new InvalidTransition('This paper is already booked, or still being read.');
            }
            if (in_array($d['kind'], ScanInterpreter::NOT_BOOKABLE, true)) {
                throw new InvalidTransition('This kind of paper is not booked here: a quote, a delivery note or a credit note.');
            }
            $total = round((float) $d['total'], 3);
            if ($total <= 0) {
                throw new InvalidTransition('The total must be greater than zero.');
            }
            $supplier = self::supplier($d);
            // One paper of a supplier at a time: two scans of one bill cannot both pass the check below.
            Supplier::whereKey($supplier->id)->lockForUpdate()->first();

            $entry = null;
            $created = false;
            if (! empty($d['settles_bill_id'])) {
                $bill = VendorBill::where('supplier_id', $supplier->id)->where('currency_code', '')->find($d['settles_bill_id']);
                if (! $bill || ! $bill->isPayable()) {
                    throw new InvalidTransition('The bill this receipt pays is not open any more.');
                }
                if (empty($d['paid'])) {
                    throw new InvalidTransition('Only a paid paper can settle a bill.');
                }
                if ($total > ScanInterpreter::remaining($bill) + ScanInterpreter::TOL) {
                    throw new InvalidTransition('This receipt is higher than what is left to pay on the bill.');
                }
            } else {
                if (empty($d['allow_duplicate']) && ($twin = ScanInterpreter::duplicate($supplier->id, $d))) {
                    throw new InvalidTransition("This paper is already recorded: bill {$twin->number}.");
                }
                [$bill, $entry] = ! empty($d['purchase_order_id'])
                    ? self::billOrder($supplier, $d, $total, $user)
                    : self::billExpense($supplier, $d, $total, $user);
                $created = true;
            }
            $payment = empty($d['paid']) ? null : self::pay($bill, $supplier, $d, $total, $user);

            unset($d['allow_duplicate']);
            $scan->update([
                'status' => DocumentScan::POSTED, 'data' => ['supplier_id' => $supplier->id, 'issuer_name' => $supplier->name] + $d,
                'issues' => [], 'note' => '', 'auto_posted' => $auto,
                'supplier_id' => $supplier->id, 'vendor_bill_id' => $bill->id, 'created_bill' => $created,
                'journal_entry_id' => $entry?->id, 'payment_id' => $payment?->id, 'posted_by' => $user->id, 'posted_at' => now(),
            ]);

            return $scan->refresh();
        });
    }

    private static function supplier(array $d): Supplier
    {
        if (! empty($d['supplier_id'])) {
            return Supplier::findOrFail($d['supplier_id']);
        }
        $name = trim((string) ($d['issuer_name'] ?? ''));
        if ($name === '') {
            throw new InvalidTransition('Who issued this paper? Choose or type the supplier.');
        }

        return ScanInterpreter::supplierNamed($name)
            ?? Supplier::create(['name' => mb_substr($name, 0, 150), 'tax_id' => mb_substr((string) ($d['issuer_tax_id'] ?? ''), 0, 40)]);
    }

    /** @return array{0:VendorBill,1:JournalEntry} */
    private static function billExpense(Supplier $supplier, array $d, float $total, User $user): array
    {
        if (! isset(ScanCategory::ALL[$d['category'] ?? ''])) {
            throw new InvalidTransition('Choose what this paper is for.');
        }
        $date = $d['booking_date'];
        TaxDeclarationService::assertOpen($date, 'a supplier bill');

        $bill = VendorBill::create([
            'number' => DocumentService::nextNumber('VB', VendorBill::class), 'supplier_id' => $supplier->id, 'bill_date' => $date,
            'supplier_ref' => mb_substr((string) ($d['number'] ?? ''), 0, 120), 'status' => VendorBill::STATUS_APPROVED,
            'approved_by' => $user->id, 'approved_at' => now(), 'created_by' => $user->id,
        ]);
        $label = mb_substr((string) (($d['summary'] ?? '') ?: $supplier->name), 0, 160);
        $add = fn (float $amount, float $rate, string $text) => VendorBillLine::create([
            'vendor_bill_id' => $bill->id, 'product_id' => null, 'quantity' => 1, 'unit_price' => $amount, 'tax_rate' => $rate, 'description' => $text,
        ]);

        $stamp = round((float) ($d['stamp'] ?? 0), 3);
        $rest = round($total - $stamp, 3);
        $vat = 0.0;
        foreach (empty($d['vat_deductible']) ? [] : ($d['vat_lines'] ?? []) as $row) {
            if (abs((float) $row['base'] * (float) $row['rate'] / 100 - (float) $row['vat']) > 0.05) {
                throw new InvalidTransition("The TVA at {$row['rate']} % does not match its base.");
            }
            $gross = round((float) $row['base'] + (float) $row['vat'], 3);
            // Millimes of rounding between the rows and the total stay in the last row.
            $gross = abs($rest - $gross) <= ScanInterpreter::TOL ? $rest : $gross;
            if ($gross <= 0) {
                continue;
            }
            $rest = round($rest - $gross, 3);
            // Taken from the line, so that the entry and the TVA return always agree.
            $vat += $add($gross, (float) $row['rate'], $label)->vatAmount();
        }
        if ($rest < 0) {
            throw new InvalidTransition('The TVA rows and the timbre are higher than the total.');
        }
        if ($rest > 0) {
            $add($rest, 0, $label);
        }
        if ($stamp > 0) {
            $add($stamp, 0, 'Timbre fiscal');
        }
        $bill->load('lines')->recomputeTotal();

        $vat = round($vat, Money::SCALE);
        $expense = round($total - $stamp - $vat, 3);
        $lines = $expense > 0 ? [['account' => ScanCategory::account($d['category']), 'debit' => $expense, 'label' => $label]] : [];
        if ($stamp > 0) {
            $lines[] = ['account' => ScanCategory::account('taxes'), 'debit' => $stamp, 'label' => 'Timbre fiscal'];
        }
        if ($vat > 0) {
            $lines[] = ['account' => AccountMap::code('vat_deductible'), 'debit' => $vat, 'label' => 'TVA déductible'];
        }
        $lines[] = ['account' => AccountMap::code('payable'), 'credit' => $total, 'label' => $supplier->name];

        return [$bill, self::post($bill, $supplier, $lines, $user, $date)];
    }

    /**
     * The bill of goods already received: matched line by line with what arrived.
     *
     * @return array{0:VendorBill,1:?JournalEntry}
     */
    private static function billOrder(Supplier $supplier, array $d, float $total, User $user): array
    {
        $po = ScanInterpreter::ordersWaiting($supplier->id)->firstWhere('id', (int) $d['purchase_order_id']);
        if (! $po) {
            throw new InvalidTransition('That order is not received yet, or already has its bill.');
        }
        $stamp = round((float) ($d['stamp'] ?? 0), 3);
        if (abs(ScanInterpreter::received($po) + $stamp - $total) > ScanInterpreter::TOL) {
            throw new InvalidTransition("The total differs from what was received on {$po->number}: record this bill on the Supplier bills page.");
        }
        $bill = VendorBillService::record($supplier, $po, $po->lines->filter(fn ($l) => (float) $l->received_qty > 0)->map(fn ($l) => [
            'product' => $l->product_id, 'quantity' => $l->received_qty, 'unit_price' => $l->unit_price, 'tax_rate' => (float) $l->tax_rate,
        ])->values()->all(), $d['booking_date'], $user, mb_substr((string) ($d['number'] ?? ''), 0, 120));
        if ($bill->status !== VendorBill::STATUS_MATCHED) {
            throw new InvalidTransition("This bill does not match {$po->number}: record it on the Supplier bills page.");
        }
        if ($stamp <= 0) {
            return [$bill, null];
        }
        VendorBillLine::create(['vendor_bill_id' => $bill->id, 'product_id' => null, 'quantity' => 1, 'unit_price' => $stamp, 'tax_rate' => 0, 'description' => 'Timbre fiscal']);
        $bill->load('lines')->recomputeTotal();

        return [$bill, self::post($bill, $supplier, [
            ['account' => ScanCategory::account('taxes'), 'debit' => $stamp, 'label' => 'Timbre fiscal'],
            ['account' => AccountMap::code('payable'), 'credit' => $stamp, 'label' => $supplier->name],
        ], $user, $d['booking_date'])];
    }

    private static function post(VendorBill $bill, Supplier $supplier, array $lines, User $user, string $date): JournalEntry
    {
        return AccountingService::post(lines: $lines, user: $user, memo: trim("{$supplier->name} {$bill->supplier_ref}"),
            referenceType: 'vendor_bill', referenceId: $bill->id, date: $date, journalCode: Journal::PURCHASE, partner: ['supplier', $supplier->id]);
    }

    private static function pay(VendorBill $bill, Supplier $supplier, array $d, float $total, User $user): Payment
    {
        $method = $d['payment_method'] ?? null;
        if (! in_array($method, [Payment::METHOD_CASH, Payment::METHOD_CARD, Payment::METHOD_TRANSFER], true)) {
            throw new InvalidTransition($method === Payment::METHOD_CHEQUE
                ? 'Paid by cheque: book the paper as not paid, then register the cheque on the Cheques page.'
                : 'How was it paid: cash, card or transfer?');
        }

        return PaymentService::record([
            'direction' => Payment::DIRECTION_OUT, 'method' => $method, 'amount' => min($total, ScanInterpreter::remaining($bill)),
            // Never before the entry of the bill it pays.
            'payment_date' => max($d['booking_date'], $bill->bill_date->format('Y-m-d')), 'supplier_id' => $supplier->id,
            'bank_account_id' => $method === Payment::METHOD_CASH ? null : ($d['bank_account_id'] ?? null),
            'reference_type' => 'vendor_bill', 'reference_id' => $bill->id, 'reference' => mb_substr((string) ($d['number'] ?? ''), 0, 60),
            'notes' => trim("{$supplier->name} ".($d['number'] ?? '')),
        ], $user);
    }

    /** Take a booked paper out of the books: opposite entries on the same dates, then back to review. */
    public static function undo(DocumentScan $scan, User $user): DocumentScan
    {
        return DB::transaction(function () use ($scan, $user) {
            $scan = DocumentScan::whereKey($scan->id)->lockForUpdate()->firstOrFail();
            $bill = $scan->vendorBill;
            if ($scan->status !== DocumentScan::POSTED || ! $bill) {
                throw new InvalidTransition('This paper is not booked.');
            }
            $payment = $scan->payment;
            if ($scan->created_bill && Payment::where('reference_type', 'vendor_bill')->where('reference_id', $bill->id)->where('id', '!=', $payment?->id ?? 0)->exists()) {
                throw new InvalidTransition("Bill {$bill->number} has another payment: it cannot be undone.");
            }
            if ($payment && ReconciliationMatch::where('matchable_type', ReconciliationMatch::TYPE_PAYMENT)->where('matchable_id', $payment->id)->exists()) {
                throw new InvalidTransition('Its payment is matched with a bank statement: undo that match first.');
            }
            if ($scan->created_bill) {
                TaxDeclarationService::assertOpen($bill->bill_date->format('Y-m-d'), 'a supplier bill');
            }

            foreach (array_filter([$scan->journalEntry, $payment ? JournalEntry::find($payment->journal_entry_id) : null]) as $entry) {
                self::reverse($entry, $user);
            }
            if ($payment) {
                if ($payment->bank_account_id && ($account = BankAccount::find($payment->bank_account_id))) {
                    $account->update(['current_balance' => round((float) $account->current_balance + (float) $payment->amount, 3)]);
                }
                $scan->update(['payment_id' => null]);
                $payment->delete(); // its entry and the opposite one stay in the journal
            }
            if ($scan->created_bill) {
                $bill->update(['status' => VendorBill::STATUS_CANCELLED]);
            } elseif ($bill->status === VendorBill::STATUS_PAID) {
                $bill->update(['status' => $bill->approved_at ? VendorBill::STATUS_APPROVED : VendorBill::STATUS_MATCHED]);
            }
            $scan->update(['status' => DocumentScan::REVIEW, 'issues' => ['undone'], 'vendor_bill_id' => null, 'created_bill' => false,
                'journal_entry_id' => null, 'posted_by' => null, 'posted_at' => null, 'auto_posted' => false]);

            return $scan->refresh();
        });
    }

    private static function reverse(JournalEntry $entry, User $user): void
    {
        $entry->loadMissing('lines');
        if ($entry->lines->contains(fn ($l) => (string) $l->lettering !== '')) {
            throw new InvalidTransition("Entry {$entry->number} is lettered: remove the lettrage first.");
        }
        AccountingService::post(
            lines: $entry->lines->map(fn (JournalEntryLine $l) => ['account' => (int) $l->account_id, 'debit' => (float) $l->credit,
                'credit' => (float) $l->debit, 'label' => "Annulation {$entry->number}"])->all(),
            user: $user, memo: "Annulation {$entry->number}", referenceType: $entry->reference_type, referenceId: $entry->reference_id,
            date: \Carbon\Carbon::parse($entry->entry_date)->toDateString(), journalCode: Journal::whereKey($entry->journal_id)->value('code'),
        );
    }

    /** Forget a paper that is not in the books, with its file. */
    public static function discard(DocumentScan $scan): void
    {
        if ($scan->status === DocumentScan::POSTED) {
            throw new InvalidTransition('This paper is booked: undo it first.');
        }
        $path = $scan->path;
        $scan->delete();
        Storage::disk('local')->delete($path);
    }

    public static function readAgain(DocumentScan $scan): DocumentScan
    {
        if ($scan->status !== DocumentScan::REVIEW) {
            throw new InvalidTransition('Only a paper waiting for a check can be read again.');
        }
        $scan->update(['status' => DocumentScan::READING, 'attempts' => 0, 'started_at' => null, 'issues' => [], 'note' => '']);

        return $scan;
    }
}
