@php
  $f = fn ($n) => number_format((float) $n, 3, ',', ' ');
  $z = fn ($n) => (float) $n ? number_format((float) $n, 3, ',', ' ') : '';
  $q = fn ($n) => $n === null ? '' : rtrim(rtrim(number_format((float) $n, 2, ',', ' '), '0'), ',');
  // "Prime de rendement — 10 %": the name is translated, the figures are kept.
  $l = function ($s) { [$a, $b] = array_pad(explode(' — ', (string) $s, 2), 2, null); return \App\Support\PrintLang::html($a).($b !== null ? ' — '.e(str_replace('note', \App\Support\PrintLang::rtl() ? 'عدد' : 'note', $b)) : ''); };
  $firm = $company->legal_name ?: $company->trade_name;
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
  body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 9.5px; }
  h1 { font-size: 15px; text-align: center; margin: 8px 0 2px; }
  .sub { text-align: center; color: #4b5563; margin-bottom: 8px; }
  table { width: 100%; border-collapse: collapse; } td { vertical-align: top; }
  .r { text-align: right; } .k { color: #4b5563; }
  .id { border: 1px solid #9ca3af; } .id td { padding: 2.5px 6px; }
  .g { margin-top: 8px; } .g th { background: #e5e7eb; border: 1px solid #9ca3af; padding: 4px 5px; font-size: 8.5px; text-align: left; }
  .g td { border-left: 1px solid #9ca3af; border-right: 1px solid #9ca3af; padding: 3px 5px; }
  .g .t td { font-weight: bold; background: #f3f4f6; border: 1px solid #9ca3af; }
  .net td { border: 1.5px solid #111827; padding: 7px; font-size: 12px; font-weight: bold; }
  .small td, .small th { border: 1px solid #9ca3af; padding: 3px 5px; font-size: 8.5px; } .small th { background: #f3f4f6; }
  .draft { border: 1px solid #b91c1c; color: #b91c1c; text-align: center; padding: 3px; margin: 4px 0; }
</style></head><body>
@foreach ($slips as $s)
@php $e = $s->employee; $y = $year[$s->id]; $m = $s->run->period_month; @endphp
<div @if (! $loop->last) style="page-break-after: always" @endif>
<table><tr>
  <td><strong style="font-size:12px">{{ $firm }}</strong><br>{{ $company->address }}<br>{{ $company->postal_code }} {{ $company->city }}</td>
  <td class="r">@t('MF') : {{ $company->fullTaxId() }}<br>@t('N° employeur CNSS') : {{ $company->cnss_employer_number ?: '—' }}</td>
</tr></table>
<h1>@tb('BULLETIN DE PAIE')</h1>
<div class="sub">@t('Période du {a} au {b}', $m->copy()->startOfMonth()->format('d/m/Y'), $m->copy()->endOfMonth()->format('d/m/Y')) — {{ $s->run->number }}</div>
@if ($s->run->status === 'draft')<div class="draft">@t('Projet : cette paie n\'est pas encore approuvée')</div>@endif

<table class="id">
  <tr><td class="k" style="width:19%">@t('Nom et prénom')</td><td style="width:31%"><strong>{{ $e?->fullName() }}</strong></td><td class="k" style="width:21%">@t('Matricule')</td><td>{{ $e?->code }}</td></tr>
  <tr><td class="k">@t('Emploi')</td><td>{{ $e?->job_title ?: '—' }}</td><td class="k">@t('Classification')</td><td>{{ $e?->salaryGrid ? $e->salaryGrid->category.' / '.$e->salaryGrid->echelon : '—' }}</td></tr>
  <tr><td class="k">@t('Service')</td><td>{{ $e?->department ?: '—' }}</td><td class="k">@t('Date d\'embauche')</td><td>{{ $e?->hire_date?->format('d/m/Y') ?: '—' }}</td></tr>
  <tr><td class="k">@t('CIN')</td><td>{{ $e?->cin ?: '—' }}</td><td class="k">@t('N° d\'affiliation')</td><td>{{ $e?->cnss_number ?: '—' }}</td></tr>
  <tr><td class="k">@t('Situation familiale')</td><td>@t(['', 'Célibataire', 'Marié(e)', 'Divorcé(e)', 'Veuf(ve)'][(int) $e?->marital_status] ?? '')</td><td class="k">@t('Enfants à charge')</td><td>{{ (int) $e?->dependent_children }}</td></tr>
  <tr><td class="k">@t('Régime social')</td><td>@if ($s->social_label) @t($s->social_label) @else — @endif</td><td class="k">@t('Date de paiement')</td><td>{{ $s->run->paid_at?->format('d/m/Y') ?: '—' }}</td></tr>
</table>

<table class="g">
  <tr><th style="width:36%">@tb('Rubrique')</th><th class="r" style="width:13%">@tb('Base ou nombre')</th><th class="r" style="width:9%">@tb('Taux')</th><th class="r" style="width:14%">@tb('Gains')</th><th class="r" style="width:14%">@tb('Retenues')</th><th class="r">@tb('Part patronale')</th></tr>
  <tr><td>@t('Salaire de base')</td><td class="r">{{ $q($settings->monthlyHours()) }} h</td><td></td><td class="r">{{ $f($s->base_salary) }}</td><td></td><td></td></tr>
  @foreach ($s->lines->where('type', '!=', 'deduction') as $x)
    <tr><td>{!! $l($x->label) !!}</td><td class="r">{{ $x->hours !== null ? $q($x->hours).' h' : ($x->days !== null ? $q($x->days).' j' : '') }}</td>
      <td class="r">{{ $x->rate_percent !== null ? $q($x->rate_percent).' %' : '' }}</td>
      <td class="r">{{ $x->type === 'earning' ? $f($x->amount) : '' }}</td><td class="r">{{ $x->type === 'reduction' ? $f($x->amount) : '' }}</td><td></td></tr>
  @endforeach
  <tr class="t"><td colspan="3">@t('Salaire brut')</td><td class="r">{{ $f($s->gross_pay) }}</td><td></td><td></td></tr>
  @foreach ($s->social_detail ?? [] as $c)
    <tr><td>@t($c['label'])</td><td class="r">{{ $f($c['base']) }}</td><td class="r">{{ $q($c['employee_rate']) }} %</td><td></td><td class="r">{{ $z($c['employee']) }}</td><td class="r">{{ $z($c['employer']) }}</td></tr>
  @endforeach
  <tr><td>@t('Impôt sur le revenu (IRPP)')</td><td class="r">{{ $f($s->taxable_base) }}</td><td></td><td></td><td class="r">{{ $f($s->irpp) }}</td><td></td></tr>
  <tr><td>@t('Contribution sociale de solidarité')</td><td></td><td></td><td></td><td class="r">{{ $f($s->css) }}</td><td></td></tr>
  @foreach ($s->lines->where('type', 'deduction') as $x)
    <tr><td>{!! $l($x->label) !!}</td><td></td><td></td><td></td><td class="r">{{ $f($x->amount) }}</td><td></td></tr>
  @endforeach
  <tr class="t"><td colspan="3">@t('Total des retenues')</td><td></td><td class="r">{{ $f($s->cnss_employee + $s->irpp + $s->css + $s->deductions_total + $s->advance_recovered) }}</td><td class="r">{{ $f($s->cnss_employer) }}</td></tr>
</table>

<table class="net" style="margin-top:8px"><tr><td>@t('Net à payer (TND)')</td><td class="r" style="width:30%">{{ $f($s->net_pay) }}</td></tr></table>
<p style="margin:5px 0 8px">@t('Arrêté à la somme de') : {{ \App\Support\PrintLang::words((float) $s->net_pay) }}</p>

<table class="small">
  <tr><th style="width:25%">@tb('Cumul depuis janvier')</th><th class="r">@tb('Salaire brut')</th><th class="r">@tb('Cotisations salariales')</th><th class="r">@tb('Net imposable')</th><th class="r">@tb('IRPP + CSS')</th><th class="r">@tb('Net payé')</th></tr>
  <tr><td>{{ $m->format('Y') }}</td><td class="r">{{ $f($y['gross']) }}</td><td class="r">{{ $f($y['cnss_employee']) }}</td><td class="r">{{ $f($y['taxable']) }}</td><td class="r">{{ $f($y['irpp'] + $y['css']) }}</td><td class="r">{{ $f($y['net']) }}</td></tr>
</table>
<table class="small" style="margin-top:6px">
  <tr><th style="width:25%">@tb('Congés payés (jours)')</th><th class="r">@tb('Acquis')</th><th class="r">@tb('Pris')</th><th class="r">@tb('Solde')</th></tr>
  <tr><td>{{ $m->copy()->endOfMonth()->format('d/m/Y') }}</td><td class="r">{{ $q($s->leave_accrued) }}</td><td class="r">{{ $q($s->leave_taken) }}</td><td class="r">{{ $q($s->leave_balance) }}</td></tr>
</table>
<table style="margin-top:14px"><tr><td style="width:50%">@t('Signature et cachet de l\'employeur')</td><td class="r">@t('Signature du salarié')</td></tr></table>
</div>
@endforeach
</body></html>
