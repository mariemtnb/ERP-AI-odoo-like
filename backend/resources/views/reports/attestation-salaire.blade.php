@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('reports._attestation-style')</head>
<body>
  @include('reports._attestation-head')
  <h1>Attestation de salaire</h1>
  <div class="ref">Réf. {{ $employee->code }}</div>

  @php
    $id = $employee->cin ? ", titulaire de la pièce d'identité n° <strong>".e($employee->cin).'</strong>' : '';
    $job = $employee->job_title ? ' en qualité de '.e($employee->job_title) : '';
  @endphp
  <p>Nous soussignés, <strong>{{ $company->legal_name ?: $company->trade_name }}</strong>,
    attestons que <strong>{{ $employee->fullName() }}</strong>{!! $id !!}{{ $id ? ',' : '' }}
    employé(e) chez nous depuis le {{ $employee->hire_date->format('d/m/Y') }}{!! $job !!},
    a perçu les rémunérations suivantes ({{ $employee->currency ?: 'TND' }}) :</p>

  <table class="amounts">
    <tr><th>Mois</th><th class="r">Salaire brut</th><th class="r">CNSS</th><th class="r">IRPP + CSS</th><th class="r">Net payé</th></tr>
    @foreach ($rows as $r)
      <tr><td>{{ $r['month'] }}</td><td class="r">{{ $f($r['gross']) }}</td><td class="r">{{ $f($r['cnss']) }}</td>
        <td class="r">{{ $f($r['tax']) }}</td><td class="r">{{ $f($r['net']) }}</td></tr>
    @endforeach
    <tr><th>Total</th><th class="r">{{ $f($totals['gross']) }}</th><th class="r">{{ $f($totals['cnss']) }}</th>
      <th class="r">{{ $f($totals['tax']) }}</th><th class="r">{{ $f($totals['net']) }}</th></tr>
  </table>
  <p>Salaire de base mensuel actuel : <strong>{{ $f($employee->base_salary) }}</strong>.</p>
  <p>Cette attestation est délivrée à l'intéressé(e), sur sa demande, pour servir et valoir ce que de droit.</p>

  <div class="sign"><div class="stamp">{{ $signatory ?: 'La Direction' }}<br>Signature et cachet</div></div>
</body></html>
