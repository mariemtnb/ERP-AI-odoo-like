<?php

namespace App\Services;

use App\Models\Installment;
use App\Models\Notification;
use App\Models\PaymentInstrument;
use App\Models\Product;
use App\Models\PurchaseOrder;

/**
 * Turns the current state of the business into notifications.
 *
 * Every detector uses a stable dedupe key, so this can run on a schedule (or be
 * triggered by hand) as often as you like without creating duplicates. It
 * notifies the people who can act — managers and admins for money and stock,
 * admins for approvals.
 */
class NotificationScanner
{
    /** A cheque/traite this many days from its due date is "due soon". */
    private const DUE_SOON_DAYS = 7;

    private const MANAGERS = ['admin', 'manager'];
    private const ADMINS = ['admin'];

    /**
     * Run every detector.
     *
     * @return array<string,int>  how many notifications each created
     */
    public static function scan(): array
    {
        // Keep installment statuses current before reading them.
        InstallmentService::markOverdue();

        return [
            'fiscal_deadlines' => self::fiscalDeadlines(),
            'certificates' => self::certificatesExpiring(),
            'customer_vat_documents' => self::customerVatDocuments(),
            'salary_steps' => self::salaryStepsDue(),
            'islamic_holidays' => self::islamicHolidaysMissing(),
            'reminders_due' => self::remindersDue(),
            'cheque_followups' => self::chequeFollowups(),
            'loan_installments' => self::loanInstallmentsDue(),
            'einvoices_rejected' => self::einvoicesRejected(),
            'budgets_exceeded' => self::budgetsExceeded(),
            'undelivered_at_year_end' => self::undeliveredAtYearEnd(),
            'instruments_due' => self::instrumentsDueSoon(),
            'instruments_bounced' => self::instrumentsBounced(),
            'installments_overdue' => self::installmentsOverdue(),
            'low_stock' => self::lowStock(),
            'maintenance' => \App\Models\FeatureFlag::enabled('maintenance') ? MaintenanceService::openDueServices() + MaintenanceService::alerts() : 0,
            'purchases_pending' => self::purchasesPendingApproval(),
        ];
    }

    // ---------------- detectors ----------------

    /** Tax deadlines coming up within their alert window, and missed ones. */
    private static function fiscalDeadlines(): int
    {
        $created = 0;
        $rows = FiscalCalendarService::occurrences(now()->subMonths(3), now()->addDays(60));
        foreach ($rows as $r) {
            if (! in_array($r['status'], ['due_soon', 'overdue'], true)) {
                continue;
            }
            // Don't greet a new install with every deadline it already missed.
            if ($r['status'] === 'overdue' && ! $r['tracked']) {
                continue;
            }
            $what = $r['subject'] ? "{$r['label']} ({$r['subject']})" : $r['label'];
            $overdue = $r['status'] === 'overdue';
            $penalty = $r['penalty']['total'] ?? 0;
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => $overdue ? 'fiscal.overdue' : 'fiscal.due',
                'category' => 'tax',
                'severity' => $overdue ? Notification::CRITICAL : Notification::WARNING,
                'title' => $overdue ? "En retard : {$what}" : "Échéance fiscale le {$r['due_date']} : {$what}",
                'body' => $overdue
                    ? "Échue le {$r['due_date']}.".($penalty > 0 ? " Pénalités estimées à ce jour : {$penalty} TND." : '')
                    : "Plus que {$r['days_left']} jour(s).",
                'link' => match ($r['obligation']) {
                    'monthly_declaration' => '/declarations',
                    'tej_certificates' => '/tej',
                    default => '/fiscal-calendar',
                },
                'subject_type' => 'fiscal_obligation',
                'subject_id' => null,
                // One "due soon" and one "overdue" alert per deadline.
                'dedupe_key' => "fiscal:{$r['status']}:{$r['obligation']}:{$r['due_month']}",
            ]);
        }

        return $created;
    }

    /** Customers who are due a relance (one alert per customer and level). */
    private static function remindersDue(): int
    {
        $created = 0;
        foreach (CollectionService::dunningCandidates() as $c) {
            if (! $c['due']) {
                continue;
            }
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'collection.reminder',
                'category' => 'treasury',
                'severity' => $c['level'] >= 3 ? Notification::CRITICAL : Notification::WARNING,
                'title' => "Relance niveau {$c['level']} à envoyer : {$c['name']}",
                'body' => "{$c['amount_overdue']} TND impayés, le plus ancien depuis {$c['oldest_days']} jours.",
                'link' => '/collections',
                'subject_type' => 'customer',
                'subject_id' => $c['customer_id'],
                'dedupe_key' => "reminder:{$c['customer_id']}:{$c['level']}",
            ]);
        }

        return $created;
    }

    /** Bounced cheques: CNP late, regularisation deadline near or passed. */
    private static function chequeFollowups(): int
    {
        $created = 0;
        $today = now()->startOfDay();
        foreach (PaymentInstrument::where('status', PaymentInstrument::STATUS_BOUNCED)->where('direction', PaymentInstrument::DIRECTION_IN)->get() as $i) {
            $alert = null;
            if ($i->followup_status === 'notice' && $i->cnp_expected_at && $today->gt($i->cnp_expected_at)) {
                $alert = ['cnp', Notification::WARNING, "Certificat de non-paiement attendu : {$i->number}", 'Le délai de régularisation de 7 jours ouvrables est passé : réclamez le CNP à la banque.'];
            } elseif ($i->regularisation_deadline && $today->gte(\Carbon\Carbon::parse($i->regularisation_deadline)->subDays(30))) {
                $past = $today->gt($i->regularisation_deadline);
                $alert = [$past ? 'deadline_passed' : 'deadline', $past ? Notification::CRITICAL : Notification::WARNING,
                    ($past ? 'Délai de régularisation dépassé : ' : 'Délai de régularisation proche : ').$i->number,
                    "Échéance : {$i->regularisation_deadline}."];
            }
            if ($alert) {
                $created += NotificationService::notifyRoles(self::MANAGERS, [
                    'type' => 'cheque.followup', 'category' => 'treasury', 'severity' => $alert[1],
                    'title' => $alert[2], 'body' => $alert[3], 'link' => '/collections',
                    'subject_type' => 'instrument', 'subject_id' => $i->id,
                    'dedupe_key' => "cheque_followup:{$i->id}:{$alert[0]}",
                ]);
            }
        }

        return $created;
    }

    /** Loan and leasing instalments due within a week, or missed. */
    private static function loanInstallmentsDue(): int
    {
        $created = 0;
        $rows = \App\Models\LoanInstallment::with('loan')->where('status', 'pending')
            ->whereDate('due_date', '<=', now()->addDays(self::DUE_SOON_DAYS)->toDateString())->get();
        foreach ($rows as $i) {
            if ($i->loan?->status !== 'active') {
                continue;
            }
            $late = now()->startOfDay()->gt($i->due_date);
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'loan.installment', 'category' => 'treasury',
                'severity' => $late ? Notification::CRITICAL : Notification::WARNING,
                'title' => ($late ? 'Échéance de crédit impayée : ' : 'Échéance de crédit le '.$i->due_date->format('Y-m-d').' : ').$i->loan->label,
                'body' => "{$i->loan->number} n° {$i->sequence} — {$i->total} TND.",
                'link' => '/loans', 'subject_type' => 'loan', 'subject_id' => $i->loan_id,
                'dedupe_key' => 'loan_installment:'.$i->id.':'.($late ? 'late' : 'due'),
            ]);
        }

        return $created;
    }

    /** Expense accounts that have used up the whole amount of an approved budget. */
    private static function budgetsExceeded(): int
    {
        $created = 0;
        $today = now('Africa/Tunis')->toDateString();
        $budgets = \App\Models\Budget::where('status', \App\Models\Budget::APPROVED)
            ->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->get();
        foreach ($budgets as $b) {
            foreach (BudgetService::report($b)['rows'] as $r) {
                if ($r['type'] !== 'expense' || $r['budget'] <= 0 || $r['actual'] <= $r['budget']) {
                    continue;
                }
                $created += NotificationService::notifyRoles(self::MANAGERS, [
                    'type' => 'budget.exceeded', 'category' => 'treasury', 'severity' => Notification::WARNING,
                    'title' => "Budget dépassé : {$r['code']} {$r['name']}",
                    'body' => "{$b->name} — dépensé {$r['actual']} TND pour {$r['budget']} TND prévus.",
                    'link' => '/budgets', 'subject_type' => 'budget', 'subject_id' => $b->id,
                    'dedupe_key' => "budget:{$b->id}:{$r['code']}",
                ]);
            }
        }

        return $created;
    }

    /** A finished year still open, whose income includes goods not delivered at its last day. */
    private static function undeliveredAtYearEnd(): int
    {
        $created = 0;
        $today = now('Africa/Tunis');
        $years = \App\Models\FiscalYear::where('status', \App\Models\FiscalYear::OPEN)
            ->whereDate('ends_on', '<', $today->toDateString())
            ->whereDate('ends_on', '>=', $today->copy()->subMonths(6)->toDateString())->get();
        foreach ($years as $y) {
            $end = $y->ends_on->toDateString();
            if (\App\Models\DeliveryCutoff::whereDate('cutoff_date', $end)->where('status', 'posted')->exists()) {
                continue;
            }
            $total = DeliveryCutoffService::preview($end)['total'];
            if ($total <= 0) {
                continue;
            }
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'year_end.undelivered', 'category' => 'treasury', 'severity' => Notification::WARNING,
                'title' => "Exercice {$y->name} : ventes facturées non livrées",
                'body' => "{$total} TND HT restaient à livrer au {$end}. À constater d'avance avant de clôturer.",
                'link' => '/deferrals', 'subject_type' => 'fiscal_year', 'subject_id' => $y->id,
                'dedupe_key' => "undelivered:{$y->id}",
            ]);
        }

        return $created;
    }

    /** E-invoices refused by TTN: legally, those invoices do not exist yet. */
    private static function einvoicesRejected(): int
    {
        $created = 0;
        foreach (\App\Models\EInvoice::where('status', \App\Models\EInvoice::REJECTED)->get() as $e) {
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'einvoice.rejected', 'category' => 'sales', 'severity' => Notification::CRITICAL,
                'title' => "Facture électronique rejetée par El Fatoora : {$e->number}",
                'body' => mb_substr(implode(' ', $e->errors ?? []), 0, 500) ?: 'Corrigez la facture puis renvoyez-la.',
                'link' => '/einvoices', 'subject_type' => 'einvoice', 'subject_id' => $e->id,
                'dedupe_key' => 'einvoice_rejected:'.$e->id.':'.$e->sent_at?->timestamp,
            ]);
        }

        return $created;
    }

    /** Attestations about to expire or expired. */
    private static function certificatesExpiring(): int
    {
        $created = 0;
        foreach (\App\Models\FiscalCertificate::all() as $c) {
            $state = $c->state();
            if ($state === 'valid') {
                continue;
            }
            $name = $c->label ?: ($c->type === 'tax_clearance' ? 'Attestation de situation fiscale' : 'Attestation');
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'certificate.'.$state,
                'category' => 'tax',
                'severity' => $state === 'expired' ? Notification::CRITICAL : Notification::WARNING,
                'title' => $state === 'expired' ? "{$name} expirée" : "{$name} expire le {$c->expires_at->format('Y-m-d')}",
                'body' => 'Demandez-en une nouvelle à la recette des finances.',
                'link' => '/fiscal-calendar',
                'subject_type' => 'fiscal_certificate',
                'subject_id' => $c->id,
                'dedupe_key' => "certificate:{$state}:{$c->id}:{$c->expires_at->format('Y-m-d')}",
            ]);
        }

        return $created;
    }

    /** Suspension visas and exemption attestations of customers expiring within 30 days, or expired. */
    private static function customerVatDocuments(): int
    {
        $created = 0;
        $rows = \App\Models\Customer::whereIn('vat_regime', ['suspension', 'exempt'])->whereNotNull('vat_document_valid_until')
            ->whereDate('vat_document_valid_until', '<=', now()->addDays(30)->toDateString())->get();
        foreach ($rows as $c) {
            $expired = $c->vat_document_valid_until->lt(now()->startOfDay());
            $what = $c->vat_regime === 'suspension' ? 'Bon de commande visé (suspension de TVA)' : "Attestation d'exonération de TVA";
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'customer_vat_document.'.($expired ? 'expired' : 'expiring'),
                'category' => 'tax',
                'severity' => $expired ? Notification::CRITICAL : Notification::WARNING,
                'title' => "{$what} de {$c->name} ".($expired ? 'expiré(e)' : 'expire le '.$c->vat_document_valid_until->format('Y-m-d')),
                'body' => $expired ? 'Ses ventes seront refusées sans TVA tant que le document n\'est pas renouvelé.' : 'Demandez le nouveau document au client.',
                'link' => '/customers',
                'subject_type' => 'customer',
                'subject_id' => $c->id,
                'dedupe_key' => 'customer_vat_doc:'.($expired ? 'expired' : 'expiring').":{$c->id}:{$c->vat_document_valid_until->format('Y-m-d')}",
            ]);
        }

        return $created;
    }

    /** Employees whose next échelon of their salary grid is due. */
    private static function salaryStepsDue(): int
    {
        $created = 0;
        foreach (SalaryGridService::stepsDue() as $row) {
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'salary_step.due',
                'category' => 'hr',
                'severity' => Notification::INFO,
                'title' => "Avancement d'échelon dû : {$row['employee']['full_name']} (éch. {$row['to']['echelon']}, depuis le {$row['due_date']})",
                'body' => 'Appliquez-le dans Paie › Grilles salariales.',
                'link' => '/labour-law',
                'subject_type' => 'employee',
                'subject_id' => $row['employee']['id'],
                'dedupe_key' => "salary_step:{$row['employee']['id']}:{$row['to']['id']}",
            ]);
        }

        return $created;
    }

    /** From December, warn when next year's Islamic holidays are not typed in. */
    private static function islamicHolidaysMissing(): int
    {
        $year = now()->month === 12 ? now()->year + 1 : now()->year;
        if (! HolidayService::islamicMissing($year)) {
            return 0;
        }

        return NotificationService::notifyRoles(self::MANAGERS, [
            'type' => 'holidays.islamic_missing',
            'category' => 'hr',
            'severity' => Notification::WARNING,
            'title' => "Jours fériés religieux {$year} non saisis",
            'body' => "Saisissez les dates de l'Aïd el-Fitr, de l'Aïd el-Idha, du Ras el-Am el-Hijri et du Mouled : elles servent au décompte des congés et aux échéances fiscales.",
            'link' => '/labour-law',
            'dedupe_key' => "islamic_holidays:{$year}",
        ]);
    }

    /** Cheques and traites due within the next few days and still open. */
    private static function instrumentsDueSoon(): int
    {
        $until = now()->addDays(self::DUE_SOON_DAYS)->toDateString();
        $created = 0;

        $rows = PaymentInstrument::with(['customer', 'supplier'])
            ->whereIn('status', PaymentInstrument::OPEN_STATUSES)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<=', $until)
            ->whereDate('due_date', '>=', now()->toDateString())
            ->get();

        foreach ($rows as $i) {
            $word = $i->kind === PaymentInstrument::KIND_CHEQUE ? 'Chèque' : 'Traite';
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'instrument.due',
                'category' => 'treasury',
                'severity' => Notification::WARNING,
                'title' => "{$word} : échéance le {$i->due_date->format('d/m/Y')}",
                'body' => "{$i->number} — {$i->counterpartyLabel()} — {$i->amount} TND.",
                'link' => '/instruments',
                'subject_type' => 'instrument',
                'subject_id' => $i->id,
                'dedupe_key' => "instrument_due:{$i->id}",
            ]);
        }

        return $created;
    }

    /** Cheques/traites that came back unpaid and aren't settled. */
    private static function instrumentsBounced(): int
    {
        $created = 0;
        foreach (PaymentInstrument::where('status', PaymentInstrument::STATUS_BOUNCED)->get() as $i) {
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'instrument.bounced',
                'category' => 'treasury',
                'severity' => Notification::CRITICAL,
                'title' => $i->kind === PaymentInstrument::KIND_CHEQUE ? 'Chèque impayé' : 'Traite impayée',
                'body' => "{$i->number} — {$i->counterpartyLabel()} — {$i->amount} TND, revenu impayé.",
                'link' => '/instruments',
                'subject_type' => 'instrument',
                'subject_id' => $i->id,
                'dedupe_key' => "instrument_bounced:{$i->id}",
            ]);
        }

        return $created;
    }

    /** Instalments past their due date and not fully paid. */
    private static function installmentsOverdue(): int
    {
        $created = 0;
        $rows = Installment::with('plan.customer')
            ->whereNotIn('status', [Installment::STATUS_PAID, Installment::STATUS_CANCELLED])
            ->whereDate('due_date', '<', now()->toDateString())
            ->get();

        foreach ($rows as $i) {
            if (! $i->isOverdue()) {
                continue;   // respects the company's grace period
            }
            $who = $i->plan?->customer?->name ?? 'un client';
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'installment.overdue',
                'category' => 'treasury',
                'severity' => Notification::WARNING,
                'title' => 'Échéance en retard',
                'body' => "{$i->plan?->number} #{$i->sequence} — {$who} — "
                    . number_format($i->remainingAmount(), 3, '.', '') . ' TND restent dus.',
                'link' => '/installments',
                'subject_type' => 'installment',
                'subject_id' => $i->id,
                'dedupe_key' => "installment_overdue:{$i->id}",
            ]);
        }

        return $created;
    }

    /** Products at or below their minimum stock level. */
    private static function lowStock(): int
    {
        $created = 0;
        $rows = Product::where('is_active', true)
            ->whereColumn('quantity_in_stock', '<=', 'min_stock_level')
            ->get();

        foreach ($rows as $p) {
            $created += NotificationService::notifyRoles(self::MANAGERS, [
                'type' => 'stock.low',
                'category' => 'inventory',
                'severity' => Notification::WARNING,
                'title' => "Stock faible : {$p->name}",
                'body' => "{$p->sku} — " . (float) $p->quantity_in_stock . ' restant(s) '
                    . '(minimum ' . (float) $p->min_stock_level . '). Pensez à recommander.',
                'link' => '/products',
                'subject_type' => 'product',
                'subject_id' => $p->id,
                'dedupe_key' => "stock_low:{$p->id}",
            ]);
        }

        return $created;
    }

    /** Purchase orders waiting for an admin to approve them. */
    private static function purchasesPendingApproval(): int
    {
        $created = 0;
        $rows = PurchaseOrder::with('supplier')
            ->where('status', PurchaseOrder::STATUS_PENDING_APPROVAL)
            ->get();

        foreach ($rows as $po) {
            $created += NotificationService::notifyRoles(self::ADMINS, [
                'type' => 'purchase.pending_approval',
                'category' => 'purchasing',
                'severity' => Notification::INFO,
                'title' => 'Bon de commande à approuver',
                'body' => "{$po->number} — {$po->supplier?->name} — {$po->total_amount}.",
                'link' => '/purchases',
                'subject_type' => 'purchase',
                'subject_id' => $po->id,
                'dedupe_key' => "po_pending:{$po->id}",
            ]);
        }

        return $created;
    }
}
