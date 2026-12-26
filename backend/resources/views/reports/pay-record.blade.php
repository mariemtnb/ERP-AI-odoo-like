@php
  $f = fn ($n) => (float) $n ? number_format((float) $n, 3, ',', ' ') : '—';
  $rows = ['base' => 'Salaire de base', 'overtime' => 'Heures supplémentaires', 'bonuses' => 'Primes et indemnités', 'back_pay' => 'Rappels de salaire', 'absences' => 'Absences et retards', 'gross' => 'Salaire brut',
    'cnss_employee' => 'Cotisations salariales', 'taxable' => 'Net imposable', 'irpp' => 'IRPP', 'css' => 'CSS', 'advances' => 'Avances et acomptes', 'deductions' => 'Autres retenues', 'net' => 'Net à payer', 'cnss_employer' => 'Part patronale'];
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('FICHE INDIVIDUELLE DE PAIE')</h1><div class="sub">@t('Exercice') {{ $d['year'] }}</div>
<table class="g" style="margin-bottom:8px">
  <tr><th>@t('Nom et prénom')</th><td><strong>{{ $employee->fullName() }}</strong></td><th>@t('Matricule')</th><td>{{ $employee->code }}</td><th>@t('CIN')</th><td>{{ $employee->cin ?: '—' }}</td></tr>
  <tr><th>@t('Emploi')</th><td>{{ $employee->job_title ?: '—' }}</td><th>@t('Date d\'embauche')</th><td>{{ $employee->hire_date?->format('d/m/Y') ?: '—' }}</td><th>@t('N° d\'affiliation')</th><td>{{ $employee->cnss_number ?: '—' }}</td></tr>
  <tr><th>@t('Situation familiale')</th><td>@t(['', 'Célibataire', 'Marié(e)', 'Divorcé(e)', 'Veuf(ve)'][(int) $employee->marital_status] ?? '')</td><th>@t('Enfants à charge')</th><td>{{ (int) $employee->dependent_children }}</td><th>@t('Classification')</th><td>{{ $employee->salaryGrid ? $employee->salaryGrid->category.' / '.$employee->salaryGrid->echelon : '—' }}</td></tr>
</table>
<table class="g" style="font-size:7px">
  <tr><th style="width:13%">@tb('Rubrique')</th>@for ($i = 1; $i <= 12; $i++)<th class="r">{{ sprintf('%02d', $i) }}@if ($d['months'][$i]['draft'] ?? false) *@endif</th>@endfor<th class="r" style="width:8.5%">@tb('Total')</th></tr>
  @foreach ($rows as $k => $label)
    <tr @if (in_array($k, ['gross', 'net'])) class="tot" @endif><td>@t($label)</td>@for ($i = 1; $i <= 12; $i++)<td class="r">{{ $d['months'][$i] ? $f($d['months'][$i][$k]) : '' }}</td>@endfor<td class="r"><strong>{{ $f($d['totals'][$k]) }}</strong></td></tr>
  @endforeach
</table>
@if (collect($d['months'])->contains(fn ($m) => $m['draft'] ?? false))<div class="muted">* @t('Projet : cette paie n\'est pas encore approuvée')</div>@endif
<table style="margin-top:9px"><tr>
  <td style="width:48%;vertical-align:top"><table class="g">
    <tr class="sec"><td colspan="3">@t('Changements de salaire')</td></tr>
    <tr><th>@tb('À partir du')</th><th class="r">@tb('Ancien salaire')</th><th class="r">@tb('Nouveau salaire')</th></tr>
    @forelse ($d['raises'] as $c)<tr><td>{{ $c->effective_date->format('d/m/Y') }}</td><td class="r">{{ $f($c->old_salary) }}</td><td class="r">{{ $f($c->new_salary) }}</td></tr>@empty<tr><td colspan="3">—</td></tr>@endforelse
  </table></td><td style="width:4%"></td>
  <td style="vertical-align:top"><table class="g">
    <tr class="sec"><td colspan="4">@t('Avances et acomptes')</td></tr>
    <tr><th>@tb('Numéro')</th><th>@tb('Date')</th><th class="r">@tb('Montant')</th><th class="r">@tb('Reste à récupérer')</th></tr>
    @forelse ($d['advances'] as $a)<tr><td>{{ $a->number }}</td><td>{{ $a->paid_at?->format('d/m/Y') }}</td><td class="r">{{ $f($a->amount) }}</td><td class="r">{{ $f($a->remaining()) }}</td></tr>@empty<tr><td colspan="4">—</td></tr>@endforelse
  </table></td>
</tr></table>
@php $n = fn ($x) => rtrim(rtrim(number_format((float) $x, 2, ',', ' '), '0'), ','); @endphp
<p>@t('Congés payés (jours)') — @t('Acquis') : {{ $n($d['leave']['allowance']) }} · @t('Pris') : {{ $n($d['leave']['used']) }} · @t('Solde') : <strong>{{ $n($d['leave']['remaining']) }}</strong> ({{ \Carbon\Carbon::parse($d['leave']['as_of'])->format('d/m/Y') }})</p>
</body></html>
