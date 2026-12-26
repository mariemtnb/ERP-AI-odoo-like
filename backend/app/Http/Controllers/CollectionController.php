<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTransition;
use App\Exceptions\UnbalancedEntry;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\CustomerReminder;
use App\Models\InstallmentPlan;
use App\Models\LateInterestCharge;
use App\Models\PaymentInstrument;
use App\Services\CollectionService;
use App\Services\CustomerCreditService;
use App\Support\PrintPdf as Pdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Credit control and collections (recouvrement). */
class CollectionController extends Controller
{
    public function aging()
    {
        return response()->json(CustomerCreditService::aging());
    }

    public function customerStatus(Customer $customer)
    {
        return response()->json(CustomerCreditService::status($customer) + [
            'name' => $customer->name, 'email' => $customer->email, 'phone' => $customer->phone,
            'doubtful_amount' => (float) $customer->doubtful_amount, 'provision_amount' => (float) $customer->provision_amount,
            'written_off_amount' => (float) $customer->written_off_amount,
            'plans' => InstallmentPlan::where('customer_id', $customer->id)->where('status', InstallmentPlan::STATUS_ACTIVE)->get()
                ->map(fn ($p) => ['id' => $p->id, 'number' => $p->number, 'interest' => CollectionService::interestPreview($p)])->values()->all(),
            'reminders' => CustomerReminder::where('customer_id', $customer->id)->orderByDesc('id')->limit(20)->get()->map->toApi()->values()->all(),
            'interest_notes' => LateInterestCharge::where('customer_id', $customer->id)->orderByDesc('id')->get()->map->toApi()->values()->all(),
        ]);
    }

    // ---- late interest
    public function chargeInterest(Request $request, InstallmentPlan $plan)
    {
        return $this->run(fn () => CollectionService::chargeInterest($plan, $request->user())->toApi(), 201);
    }

    public function debitNote(LateInterestCharge $charge)
    {
        return Pdf::loadView('reports.debit-note', ['n' => $charge->load('plan', 'customer'), 'company' => CompanyProfile::current()])
            ->download("{$charge->number}.pdf");
    }

    // ---- relances
    public function dunning()
    {
        return response()->json([
            'candidates' => CollectionService::dunningCandidates(),
            'recent' => CustomerReminder::with('customer')->orderByDesc('id')->limit(50)->get()->map->toApi()->values()->all(),
        ]);
    }

    public function createReminder(Request $request, Customer $customer)
    {
        $data = $request->validate(['level' => ['sometimes', 'nullable', 'integer', 'between:1,3']]);

        return $this->run(fn () => CollectionService::createReminder($customer, $request->user(), $data['level'] ?? null)->load('customer')->toApi(), 201);
    }

    public function sendReminder(Request $request, CustomerReminder $reminder)
    {
        $data = $request->validate(['channels' => ['required', 'array', 'min:1'], 'channels.*' => [Rule::in(['email', 'sms', 'letter'])]]);

        return $this->run(fn () => CollectionService::sendReminder($reminder, $data['channels'])->toApi());
    }

    public function reminderLetter(CustomerReminder $reminder)
    {
        return response(CollectionService::reminderPdf($reminder), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"relance-{$reminder->id}.pdf\"",
        ]);
    }

    // ---- doubtful customers
    public function markDoubtful(Request $request, Customer $customer)
    {
        $data = $request->validate(['provision_percent' => ['required', 'numeric', 'min:0', 'max:100']]);

        return $this->run(fn () => CollectionService::markDoubtful($customer, (float) $data['provision_percent'], $request->user())->toApi());
    }

    public function setProvision(Request $request, Customer $customer)
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0']]);

        return $this->run(fn () => CollectionService::setProvision($customer, (float) $data['amount'], $request->user())->toApi());
    }

    public function writeOff(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            // Recover the TVA of the debt (régularisation): needs the document proving it is lost.
            'recover_vat' => ['sometimes', 'boolean'],
            'vat_justification' => ['required_if_accepted:recover_vat', 'nullable', 'string', 'max:255'],
        ]);

        return $this->run(fn () => CollectionService::writeOff($customer, (float) $data['amount'], $request->user(),
            ($data['recover_vat'] ?? false) ? (string) ($data['vat_justification'] ?? '') : null)->toApi());
    }

    // ---- bounced cheques
    public function bounced()
    {
        return response()->json(['results' => PaymentInstrument::with('customer')->where('direction', PaymentInstrument::DIRECTION_IN)
            ->where('status', PaymentInstrument::STATUS_BOUNCED)->orderBy('bounced_at')->get()
            ->map(fn ($i) => $i->toApi() + ['customer_name' => $i->customer?->name])->values()->all()]);
    }

    public function followup(Request $request, PaymentInstrument $instrument)
    {
        $data = $request->validate([
            'step' => ['required', Rule::in(['cnp', 'complaint', 'regularised', 'written_off'])],
            'date' => ['required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->run(fn () => CollectionService::followupStep($instrument, $data['step'], $data['date'], (string) ($data['notes'] ?? ''))->toApi());
    }

    private function run(callable $fn, int $status = 200)
    {
        try {
            return response()->json($fn(), $status);
        } catch (InvalidTransition|UnbalancedEntry $e) {
            return response()->json(['detail' => $e->getMessage()], 422);
        }
    }
}
