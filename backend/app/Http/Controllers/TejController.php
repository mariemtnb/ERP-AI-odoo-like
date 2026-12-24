<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Models\Payment;
use App\Models\TejDeclaration;
use App\Services\TejService;
use Illuminate\Http\Request;

/** TEJ: monthly files of retenue certificates for tej.finances.gov.tn. */
class TejController extends Controller
{
    /** The twelve months of a year. */
    public function year(Request $request)
    {
        $data = $request->validate(['year' => ['sometimes', 'integer', 'min:2024', 'max:2100']]);

        return response()->json(TejService::year((int) ($data['year'] ?? now()->year)));
    }

    /** One month: certificates, missing data, files. */
    public function month(int $year, int $month)
    {
        abort_unless($month >= 1 && $month <= 12 && $year >= 2024 && $year <= 2100, 404);

        return response()->json(TejService::month($year, $month));
    }

    /** Build the file of a month (initial, or rectificative with modifications / cancellations). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2024', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'act' => ['sometimes', 'integer', 'in:0,1'],
            'modify' => ['sometimes', 'array'],
            'modify.*' => ['integer'],
            'cancel' => ['sometimes', 'array'],
            'cancel.*' => ['integer'],
        ]);

        return $this->run(fn () => TejService::create((int) $data['year'], (int) $data['month'], (int) ($data['act'] ?? 0),
            $data['modify'] ?? [], $data['cancel'] ?? [], $request->user())->toApi(), 201);
    }

    /** The XML file, named as TEJ requires. */
    public function download(TejDeclaration $declaration)
    {
        return response($declaration->xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$declaration->filename}\"",
        ]);
    }

    /** Mark a file as deposited on TEJ. */
    public function file(Request $request, TejDeclaration $declaration)
    {
        $data = $request->validate([
            'filed_at' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        return $this->run(fn () => TejService::markFiled($declaration, $data['filed_at'], (string) ($data['reference'] ?? ''), $request->user())->toApi());
    }

    public function destroy(TejDeclaration $declaration)
    {
        try {
            TejService::deleteDraft($declaration);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }

        return response()->noContent();
    }

    /** Number TEJ gave a certificate. */
    public function number(Request $request, Payment $payment)
    {
        $data = $request->validate(['tej_number' => ['present', 'nullable', 'string', 'max:60']]);

        return $this->run(fn () => TejService::setNumber($payment, (string) ($data['tej_number'] ?? ''))->toApi());
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
