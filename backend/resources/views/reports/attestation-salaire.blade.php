@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('reports._attestation-style')</head>
<body>
  @include('reports._attestation-head')
  <h1>@tb('Attestation de salaire')</h1>
  <div class="ref">@t('Réf.') {{ $employee->code }}</div>

  @php
    $firm = $company->legal_name ?: $company->trade_name;
    $id = $employee->cin ? ", titulaire de la pièce d'identité n° <strong>".e($employee->cin).'</strong>' : '';
    $job = $employee->job_title ? ' en qualité de '.e($employee->job_title) : '';
  @endphp
  @if (\App\Support\PrintLang::fr())
  <p>Nous soussignés, <strong>{{ $firm }}</strong>, attestons que <strong>{{ $employee->fullName() }}</strong>{!! $id !!}{{ $id ? ',' : '' }}
    employé(e) chez nous depuis le {{ $employee->hire_date->format('d/m/Y') }}{!! $job !!}, a perçu les rémunérations suivantes ({{ $employee->currency ?: 'TND' }}) :</p>
  @endif
  @if (\App\Support\PrintLang::ar())
  <p dir="rtl" style="text-align:{{ \App\Support\PrintLang::rtl() ? 'left' : 'right' }}">نحن الممضون أسفله، شركة <strong>{{ $firm }}</strong>، نشهد بأن السيد(ة) <strong>{{ $employee->fullName() }}</strong>@if ($employee->cin)، صاحب(ة) وثيقة الهوية عدد <strong>{{ $employee->cin }}</strong>@endif،
    العامل(ة) لدينا منذ {{ $employee->hire_date->format('d/m/Y') }}@if ($employee->job_title) بخطة {{ $employee->job_title }}@endif، قد تقاضى (تقاضت) الأجور التالية ({{ $employee->currency ?: 'TND' }}):</p>
  @endif

  <table class="amounts">
    <tr><th>@tb('Mois')</th><th class="r">@tb('Salaire brut')</th><th class="r">@tb('CNSS')</th><th class="r">@tb('IRPP + CSS')</th><th class="r">@tb('Net payé')</th></tr>
    @foreach ($rows as $r)
      <tr><td>{{ $r['month'] }}</td><td class="r">{{ $f($r['gross']) }}</td><td class="r">{{ $f($r['cnss']) }}</td>
        <td class="r">{{ $f($r['tax']) }}</td><td class="r">{{ $f($r['net']) }}</td></tr>
    @endforeach
    <tr><th>@tb('Total')</th><th class="r">{{ $f($totals['gross']) }}</th><th class="r">{{ $f($totals['cnss']) }}</th>
      <th class="r">{{ $f($totals['tax']) }}</th><th class="r">{{ $f($totals['net']) }}</th></tr>
  </table>
  <p>@t('Salaire de base mensuel actuel') : <strong>{{ $f($employee->base_salary) }}</strong>.</p>
  <p>@t('Cette attestation est délivrée à l\'intéressé(e), sur sa demande, pour servir et valoir ce que de droit').</p>

  <div class="sign"><div class="stamp">@t($signatory ?: 'La Direction')<br>@t('Signature et cachet')</div></div>
</body></html>
