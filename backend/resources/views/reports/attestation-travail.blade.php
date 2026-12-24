<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('reports._attestation-style')</head>
<body>
  @include('reports._attestation-head')
  <h1>Attestation de travail</h1>
  <div class="ref">Réf. {{ $employee->code }}</div>

  @php
    $who = e($employee->fullName());
    $id = $employee->cin ? ', titulaire '.((string) $employee->id_type === '3' ? 'de la carte de séjour' : 'de la CIN').' n° <strong>'.e($employee->cin).'</strong>' : '';
    $cnss = $employee->cnss_number ? ', immatriculé(e) à la CNSS sous le n° '.e($employee->cnss_number) : '';
    $hired = '<strong>'.($employee->hire_date?->format('d/m/Y') ?? '—').'</strong>';
    $job = $employee->job_title ? ' en qualité de <strong>'.e($employee->job_title).'</strong>' : '';
    $dept = $employee->department ? ', au service '.e($employee->department) : '';
    $left = $employee->end_date && $employee->end_date->lte($date);
  @endphp
  <p>Nous soussignés, <strong>{{ $company->legal_name ?: $company->trade_name }}</strong>,
    attestons par la présente que <strong>{!! $who !!}</strong>{!! $id !!}{!! $cnss !!}{{ $id || $cnss ? ',' : '' }}
    @if ($left)
      a été employé(e) au sein de notre société du {!! $hired !!} au <strong>{{ $employee->end_date->format('d/m/Y') }}</strong>{!! $job !!}.
    @else
      est employé(e) au sein de notre société depuis le {!! $hired !!}{!! $job !!}{!! $dept !!}, et fait toujours partie de notre personnel à ce jour.
    @endif
  </p>
  @if ($grid)
    <p>Classification : {{ $grid->convention }}, catégorie {{ $grid->category }}, échelon {{ $grid->echelon }}.</p>
  @endif
  <p>Cette attestation est délivrée à l'intéressé(e), sur sa demande, pour servir et valoir ce que de droit.</p>

  <div class="sign"><div class="stamp">{{ $signatory ?: 'La Direction' }}<br>Signature et cachet</div></div>
  <div class="foot">{{ $company->legal_name ?: $company->trade_name }} — {{ $company->trade_register ? 'RNE '.$company->trade_register : '' }}</div>
</body></html>
