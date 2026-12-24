<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\BankAccount;
use App\Models\CompanyProfile;
use App\Models\DocumentScan;
use App\Models\Supplier;
use App\Models\VendorBill;
use App\Services\Scan\DocumentScanService;
use App\Services\Scan\ScanCategory;
use App\Services\Scan\ScanInterpreter;
use App\Support\AccountMap;
use App\Support\DrfPagination;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/** Scan any paper: upload, follow, correct, book, undo. */
class DocumentScanController extends Controller
{
    private const WITH = ['supplier', 'vendorBill', 'journalEntry', 'payment', 'creator'];

    public function index(Request $request)
    {
        $status = $request->query('status');
        $query = DocumentScan::with(self::WITH)->when(in_array($status, DocumentScan::STATUSES, true), fn ($q) => $q->where('status', $status))->orderByDesc('id');

        return response()->json(DrfPagination::paginate($query, $request, fn (DocumentScan $s) => $s->toApi()) + [
            'counts' => (object) DocumentScan::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'auto_post' => (bool) CompanyProfile::current()->scan_auto_post,
        ]);
    }

    public function options()
    {
        $categories = [];
        foreach (ScanCategory::ALL as $key => [$mapping, $deductible]) {
            $categories[] = ['key' => $key, 'account' => AccountMap::codeOrNull($mapping), 'vat_deductible' => $deductible];
        }

        return response()->json([
            'categories' => $categories,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'bank_accounts' => BankAccount::where('is_active', true)->orderBy('id')->get(['id', 'label']),
        ]);
    }

    /** Open bills and received orders of a supplier: what a paper can be linked to. */
    public function links(Supplier $supplier)
    {
        return response()->json([
            'bills' => VendorBill::where('supplier_id', $supplier->id)->where('currency_code', '')
                ->whereIn('status', [VendorBill::STATUS_MATCHED, VendorBill::STATUS_APPROVED])->orderByDesc('id')->limit(50)->get()
                ->map(fn ($b) => ['id' => $b->id, 'number' => $b->number, 'supplier_ref' => $b->supplier_ref, 'remaining' => ScanInterpreter::remaining($b)]),
            'orders' => ScanInterpreter::ordersWaiting($supplier->id)
                ->map(fn ($p) => ['id' => $p->id, 'number' => $p->number, 'received' => ScanInterpreter::received($p)])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,pdf', 'max:10240']]);

        return $this->run(fn () => DocumentScanService::store($request->file('file'), $request->user()), 201);
    }

    public function show(DocumentScan $scan)
    {
        return response()->json($scan->load(self::WITH)->toApi(true));
    }

    public function file(DocumentScan $scan)
    {
        abort_unless(Storage::disk('local')->exists($scan->path), 404);

        return Storage::disk('local')->response($scan->path, null, ['Content-Type' => $scan->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    public function book(Request $request, DocumentScan $scan)
    {
        $d = $request->validate([
            'kind' => ['required', Rule::in(ScanInterpreter::KINDS)],
            'category' => ['nullable', Rule::in(array_keys(ScanCategory::ALL))],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'issuer_name' => ['nullable', 'string', 'max:150'],
            'issuer_tax_id' => ['nullable', 'string', 'max:40'],
            'number' => ['nullable', 'string', 'max:120'],
            'date' => ['required', 'date_format:Y-m-d'],
            'booking_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Africa/Tunis')->toDateString()],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'total' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'stamp' => ['nullable', 'numeric', 'min:0'],
            'vat_deductible' => ['required', 'boolean'],
            'vat_lines' => ['present', 'array', 'max:6'],
            'vat_lines.*.rate' => ['required', 'numeric', 'gt:0', 'max:100'],
            'vat_lines.*.base' => ['required', 'numeric', 'min:0'],
            'vat_lines.*.vat' => ['required', 'numeric', 'min:0'],
            'paid' => ['required', 'boolean'],
            'payment_method' => ['nullable', Rule::in(['cash', 'card', 'bank_transfer', 'cheque'])],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'settles_bill_id' => ['nullable', 'integer'],
            'purchase_order_id' => ['nullable', 'integer'],
            'summary' => ['nullable', 'string', 'max:160'],
            'allow_duplicate' => ['sometimes', 'boolean'],
        ]);

        return $this->run(fn () => DocumentScanService::book($scan, $d, $request->user()));
    }

    public function undo(Request $request, DocumentScan $scan)
    {
        return $this->run(fn () => DocumentScanService::undo($scan, $request->user()));
    }

    public function readAgain(DocumentScan $scan)
    {
        return $this->run(fn () => DocumentScanService::readAgain($scan));
    }

    public function destroy(DocumentScan $scan)
    {
        try {
            DocumentScanService::discard($scan);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        }

        return response()->noContent();
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['auto_post' => ['required', 'boolean']]);
        CompanyProfile::current()->update(['scan_auto_post' => $data['auto_post']]);

        return response()->json($data);
    }

    private function run(callable $fn, int $ok = 200)
    {
        try {
            return response()->json($fn()->load(self::WITH)->toApi(true), $ok);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 409);
        } catch (UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
