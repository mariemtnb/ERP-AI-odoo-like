<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\Remark;
use App\Models\Role;
use App\Models\User;
use App\Services\DocumentService;
use App\Services\NotificationService;
use App\Support\PrintPdf;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Remarks and complaints. Everyone writes and reads them, except those about
 * staff: managers see them all, an employee only what they wrote themselves,
 * and they can only send reports about their own work.
 */
class RemarkController extends Controller
{
    private const WITH = ['author', 'assignee'];

    /** Subject types this person's role may see (custom roles are limited to some modules). */
    private static function types(User $user): array
    {
        $allowed = Role::where('key', $user->role)->first()?->moduleAllowlist();

        return array_keys(array_filter(Remark::SUBJECTS, fn ($s) => $allowed === null || in_array($s[1], $allowed, true)));
    }

    private static function visible(User $user)
    {
        $types = self::types($user);

        return Remark::with(self::WITH)->where(function ($q) use ($user, $types) {
            $q->whereIn('subject_type', $user->isManagerial() ? $types : array_diff($types, ['employee']))
                ->orWhere('created_by', $user->id)->orWhere('assigned_to', $user->id);
        });
    }

    private static function filtered(Request $request)
    {
        $d = $request->validate([
            'subject_type' => ['sometimes', 'nullable', Rule::in(array_keys(Remark::SUBJECTS))],
            'subject_id' => ['sometimes', 'nullable', 'integer'],
            'kind' => ['sometimes', 'nullable', Rule::in(Remark::KINDS)],
            'status' => ['sometimes', 'nullable', Rule::in(Remark::STATUSES)],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
        ]);
        $query = self::visible($request->user())->orderByDesc('remark_date')->orderByDesc('id');
        foreach (['subject_type', 'subject_id', 'kind', 'status'] as $k) {
            $query->when($d[$k] ?? null, fn ($q, $v) => $q->where($k, $v));
        }

        return $query->when($d['from'] ?? null, fn ($q, $v) => $q->whereDate('remark_date', '>=', $v))
            ->when($d['to'] ?? null, fn ($q, $v) => $q->whereDate('remark_date', '<=', $v));
    }

    private static function one(Remark $r, User $user): array
    {
        return $r->load(self::WITH)->toApi(Remark::names([$r]), $user);
    }

    private static function find(Request $request, int $id): Remark
    {
        return self::visible($request->user())->findOrFail($id);
    }

    public function index(Request $request)
    {
        $rows = self::filtered($request)->limit(1000)->get();
        $names = Remark::names($rows);

        return response()->json(['results' => $rows->map(fn ($r) => $r->toApi($names, $request->user()))->values()]);
    }

    /** Records to choose from, by name. Own file only for a report sent by an employee. */
    public function subjects(Request $request)
    {
        $d = $request->validate(['type' => ['required', Rule::in(array_keys(Remark::SUBJECTS))], 'search' => ['nullable', 'string', 'max:80']]);
        $user = $request->user();
        abort_unless(in_array($d['type'], self::types($user), true) || $d['type'] === 'employee', 403);
        $type = $d['type'];
        $columns = ['employee' => ['first_name', 'last_name', 'code'], 'purchase' => ['number'], 'work_order' => ['number'], 'product' => ['name', 'sku']][$type] ?? ['name'];
        $query = Remark::SUBJECTS[$type][0]::query()->with(['purchase' => ['supplier'], 'work_order' => ['product']][$type] ?? []);
        if ($type === 'employee' && ! $user->isManagerial()) {
            $query->where('user_id', $user->id);
        }
        foreach (preg_split('/\s+/', mb_strtolower(trim($d['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(function ($q) use ($columns, $word, $type) {
                foreach ($columns as $c) {
                    $q->orWhereRaw("LOWER({$c}) LIKE ?", ["%{$word}%"]);
                }
                if ($type === 'purchase') {
                    $q->orWhereHas('supplier', fn ($s) => $s->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"]));
                }
                if ($type === 'work_order') {
                    $q->orWhereHas('product', fn ($s) => $s->whereRaw('LOWER(name) LIKE ?', ["%{$word}%"]));
                }
            });
        }

        return response()->json(['results' => $query->orderByDesc('id')->limit(30)->get()
            ->map(fn ($m) => ['id' => $m->id, 'name' => Remark::nameOf($type, $m)])->sortBy('name')->values()]);
    }

    /** Who can be asked to deal with a remark. */
    public function people()
    {
        return response()->json(['results' => User::where('is_active', true)->orderBy('email')->get()
            ->map(fn ($u) => ['id' => $u->id, 'name' => Remark::person($u)])]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $d = $request->validate([
            'subject_type' => ['required', Rule::in(array_keys(Remark::SUBJECTS))],
            'subject_id' => ['required', 'integer'],
        ] + $this->rules($user));
        $own = $d['subject_type'] === 'employee' && Employee::whereKey($d['subject_id'])->where('user_id', $user->id)->exists();
        if (! $user->isManagerial() && $d['subject_type'] === 'employee') {
            if (! $own || ($d['kind'] ?? '') !== 'report') {
                return response()->json(['detail' => 'You can only send reports about your own work.'], 403);
            }
        } elseif (! in_array($d['subject_type'], self::types($user), true)) {
            return response()->json(['detail' => 'Your role does not have access to this module.'], 403);
        }
        Remark::SUBJECTS[$d['subject_type']][0]::findOrFail($d['subject_id']);

        $remark = Remark::create($d + ['number' => DocumentService::nextNumber('REM', Remark::class), 'remark_date' => now('Africa/Tunis')->toDateString(), 'created_by' => $user->id]);
        $data = self::one($remark, $user);
        $note = ['type' => 'remark.new', 'category' => 'system', 'title' => "Nouvelle remarque {$remark->number} : {$data['subject_name']}", 'body' => $remark->title,
            'link' => '/remarks', 'subject_type' => 'remark', 'subject_id' => $remark->id];
        if ($remark->assigned_to) {
            $this->tell($remark->assignee, $user, $note);
        } elseif ($remark->kind === 'complaint' || $remark->kind === 'report' || $remark->priority === 'high') {
            foreach (NotificationService::usersWithRoles(['admin', 'manager']) as $u) {
                $this->tell($u, $user, $note);
            }
        }

        return response()->json($data, 201);
    }

    public function update(Request $request, int $remark)
    {
        $user = $request->user();
        $r = self::find($request, $remark);
        abort_unless($user->isManagerial() || $r->created_by === $user->id, 403);
        $before = $r->assigned_to;
        $d = $request->validate($this->rules($user, true));
        if (! $user->isManagerial() && $r->subject_type === 'employee') {
            unset($d['kind']); // stays a report
        }
        $r->update($d);
        if ($r->assigned_to && $r->assigned_to !== $before) {
            $this->tell($r->assignee()->first(), $user, ['type' => 'remark.assigned', 'category' => 'system', 'title' => "Remarque à traiter : {$r->number}", 'body' => $r->title,
                'link' => '/remarks', 'subject_type' => 'remark', 'subject_id' => $r->id]);
        }

        return response()->json(self::one($r->refresh(), $user));
    }

    /** Take in hand, resolve with an answer, or open again. */
    public function status(Request $request, int $remark)
    {
        $user = $request->user();
        $r = self::find($request, $remark);
        abort_unless($user->isManagerial() || $r->assigned_to === $user->id, 403);
        $d = $request->validate(['status' => ['required', Rule::in(Remark::STATUSES)], 'resolution' => ['required_if:status,resolved', 'nullable', 'string', 'max:2000']]);
        $done = $d['status'] === Remark::RESOLVED;
        $r->update(['status' => $d['status'], 'resolved_at' => $done ? now() : null] + ($done ? ['resolution' => trim($d['resolution'])] : []));
        if ($done) {
            $this->tell($r->author, $user, ['type' => 'remark.resolved', 'category' => 'system', 'title' => "Remarque traitée : {$r->number}", 'body' => $r->resolution,
                'link' => '/remarks', 'subject_type' => 'remark', 'subject_id' => $r->id]);
        }

        return response()->json(self::one($r->refresh(), $user));
    }

    public function destroy(Request $request, int $remark)
    {
        $r = self::find($request, $remark);
        abort_unless($request->user()->isManagerial() || ($r->created_by === $request->user()->id && $r->status === Remark::OPEN), 403);
        $r->delete();

        return response()->noContent();
    }

    public function pdf(Request $request)
    {
        $rows = self::filtered($request)->limit(1000)->get();

        return PrintPdf::loadView('reports.remarks', ['rows' => $rows, 'names' => Remark::names($rows), 'company' => \App\Models\CompanyProfile::current(),
            'from' => $request->query('from'), 'to' => $request->query('to')])
            ->setPaper([0, 0, 841.89, 595.28])->numbered()->download('remarques.pdf');
    }

    private function rules(User $user, bool $partial = false): array
    {
        $must = $partial ? 'sometimes' : 'required';

        return [
            'kind' => [$must, Rule::in(Remark::KINDS)],
            'priority' => ['sometimes', Rule::in(Remark::PRIORITIES)],
            'title' => [$must, 'string', 'max:160'],
            'body' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'remark_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
        ] + ($user->isManagerial() ? ['assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id']] : []);
    }

    private function tell(?User $to, User $from, array $note): void
    {
        if ($to && $to->id !== $from->id) {
            NotificationService::notify($to, $note);
        }
    }
}
