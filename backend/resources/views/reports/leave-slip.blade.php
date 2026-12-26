@php $n = fn ($x) => rtrim(rtrim(number_format((float) $x, 2, ',', ' '), '0'), ',') ?: '0'; @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('reports._attestation-style')</head>
<body>
  @include('reports._attestation-head')
  <h1>@tb('Titre de congé')</h1>
  <div class="ref">@t('Réf.') {{ $employee->code }} — {{ $l->id }}</div>
  <table class="amounts">
    <tr><th style="width:45%">@tb('Nom et prénom')</th><td><strong>{{ $employee->fullName() }}</strong></td></tr>
    <tr><th>@tb('Emploi')</th><td>{{ $employee->job_title ?: '—' }}</td></tr>
    <tr><th>@tb('Nature du congé')</th><td>@t(['annual' => 'Congé annuel payé', 'sick' => 'Congé de maladie', 'unpaid' => 'Congé sans solde'][$l->type] ?? $l->type)</td></tr>
    <tr><th>@tb('Du')</th><td>{{ $l->start_date->format('d/m/Y') }}</td></tr>
    <tr><th>@tb('Au (inclus)')</th><td>{{ $l->end_date->format('d/m/Y') }}</td></tr>
    <tr><th>@tb('Nombre de jours')</th><td>{{ $n($l->days) }}</td></tr>
    <tr><th>@tb('Reprise du travail')</th><td>{{ \Carbon\Carbon::parse($back)->format('d/m/Y') }}</td></tr>
    @if ($l->type === 'annual')<tr><th>@tb('Solde après ce congé (jours)')</th><td>{{ $n($balance['remaining']) }}</td></tr>@endif
  </table>
  <table class="sign"><tr><td>@t('Signature du salarié')</td><td class="r">@t('Signature et cachet de l\'employeur')</td></tr></table>
</body></html>
