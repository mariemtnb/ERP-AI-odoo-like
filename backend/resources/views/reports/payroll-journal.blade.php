@php
  $f = fn ($n) => (float) $n ? number_format((float) $n, 3, ',', ' ') : '—';
  $cols = ['base' => 'Salaire de base', 'extra' => 'Primes, HS et rappels', 'absences' => 'Absences et retards', 'gross' => 'Salaire brut', 'cnss_employee' => 'Cotisations salariales', 'taxable' => 'Net imposable',
    'tax' => 'IRPP + CSS', 'taken' => 'Avances et retenues', 'net' => 'Net à payer', 'cnss_employer' => 'Part patronale'];
  $v = fn ($r, $k) => match ($k) { 'extra' => $r['overtime'] + $r['bonuses'] + $r['back_pay'], 'tax' => $r['irpp'] + $r['css'], 'taken' => $r['advances'] + $r['deductions'], default => $r[$k] };
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('JOURNAL DE PAIE')</h1>
<div class="sub">@t('Du {a} au {b}', \Carbon\Carbon::parse($d['from'])->format('d/m/Y'), \Carbon\Carbon::parse($d['to'])->format('d/m/Y')) — @t('N° employeur CNSS') : {{ $company->cnss_employer_number ?: '—' }}</div>
@foreach ($d['months'] as $m)
<table class="g" style="margin-bottom:9px;font-size:8px">
  <thead>
  <tr class="sec"><td colspan="13">@t('Mois') : {{ substr($m['month'], 5) }}/{{ substr($m['month'], 0, 4) }} @if ($m['draft']) — @t('Projet : cette paie n\'est pas encore approuvée') @endif</td></tr>
  <tr><th style="width:7%">@tb('Matricule')</th><th style="width:13%">@tb('Nom et prénom')</th>@foreach ($cols as $c)<th class="r">@tb($c)</th>@endforeach<th style="width:9%">@tb('Signature')</th></tr>
  </thead>
  @foreach ($m['rows'] as $r)
    <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td>@foreach ($cols as $k => $c)<td class="r">{{ $f($v($r, $k)) }}</td>@endforeach<td>&nbsp;<br>&nbsp;</td></tr>
  @endforeach
  <tr class="tot"><td colspan="2">@t('Total')</td>@foreach ($cols as $k => $c)<td class="r">{{ $f($v($m['totals'], $k)) }}</td>@endforeach<td></td></tr>
</table>
@endforeach
@if (count($d['months']) > 1)
<table class="g" style="font-size:8px">
  <tr><th style="width:20%">@tb('Total de la période')</th>@foreach ($cols as $c)<th class="r">@tb($c)</th>@endforeach</tr>
  <tr class="tot"><td>{{ count($d['months']) }} @t('mois')</td>@foreach ($cols as $k => $c)<td class="r">{{ $f($v($d['totals'], $k)) }}</td>@endforeach</tr>
</table>
@endif
</body></html>
