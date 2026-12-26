<!DOCTYPE html>
<html><head><meta charset="utf-8">@include('reports._attestation-style')</head>
<body>
  @include('reports._attestation-head')
  <h1>@tb('Attestation de travail')</h1>
  <div class="ref">@t('Réf.') {{ $employee->code }}</div>

  @php
    $firm = $company->legal_name ?: $company->trade_name;
    $who = e($employee->fullName());
    $id = $employee->cin ? ', titulaire '.((string) $employee->id_type === '3' ? 'de la carte de séjour' : 'de la CIN').' n° <strong>'.e($employee->cin).'</strong>' : '';
    $cnss = $employee->cnss_number ? ', immatriculé(e) à la CNSS sous le n° '.e($employee->cnss_number) : '';
    $hired = '<strong>'.($employee->hire_date?->format('d/m/Y') ?? '—').'</strong>';
    $job = $employee->job_title ? ' en qualité de <strong>'.e($employee->job_title).'</strong>' : '';
    $dept = $employee->department ? ', au service '.e($employee->department) : '';
    $left = $employee->end_date && $employee->end_date->lte($date);
  @endphp
  @if (\App\Support\PrintLang::fr())
  <p>Nous soussignés, <strong>{{ $firm }}</strong>, attestons par la présente que <strong>{!! $who !!}</strong>{!! $id !!}{!! $cnss !!}{{ $id || $cnss ? ',' : '' }}
    @if ($left)
      a été employé(e) au sein de notre société du {!! $hired !!} au <strong>{{ $employee->end_date->format('d/m/Y') }}</strong>{!! $job !!}.
    @else
      est employé(e) au sein de notre société depuis le {!! $hired !!}{!! $job !!}{!! $dept !!}, et fait toujours partie de notre personnel à ce jour.
    @endif
  </p>
  @endif
  @if (\App\Support\PrintLang::ar())
  <p dir="rtl" style="text-align:{{ \App\Support\PrintLang::rtl() ? 'left' : 'right' }}">نحن الممضون أسفله، شركة <strong>{{ $firm }}</strong>، نشهد بأن السيد(ة) <strong>{!! $who !!}</strong>@if ($employee->cin)، صاحب(ة) {{ (string) $employee->id_type === '3' ? 'بطاقة الإقامة' : 'بطاقة التعريف الوطنية' }} عدد <strong>{{ $employee->cin }}</strong>@endif
@if ($employee->cnss_number)، والمسجل(ة) بالصندوق الوطني للضمان الاجتماعي تحت عدد {{ $employee->cnss_number }}@endif،
    @if ($left)
      عمل(ت) بشركتنا من {!! $hired !!} إلى <strong>{{ $employee->end_date->format('d/m/Y') }}</strong>@if ($employee->job_title) بخطة <strong>{{ $employee->job_title }}</strong>@endif.
    @else
      يعمل (تعمل) بشركتنا منذ {!! $hired !!}@if ($employee->job_title) بخطة <strong>{{ $employee->job_title }}</strong>@endif
@if ($employee->department) بمصلحة {{ $employee->department }}@endif، ولا يزال (تزال) يباشر عمله(ا) إلى حد هذا التاريخ.
    @endif
  </p>
  @endif
  @if ($grid)
    <p>@t('Classification') : {{ $grid->convention }}, @t('catégorie {a}, échelon {b}', $grid->category, $grid->echelon).</p>
  @endif
  <p>@t('Cette attestation est délivrée à l\'intéressé(e), sur sa demande, pour servir et valoir ce que de droit').</p>

  <div class="sign"><div class="stamp">@t($signatory ?: 'La Direction')<br>@t('Signature et cachet')</div></div>
  <div class="foot">{{ $company->legal_name ?: $company->trade_name }} — {{ $company->trade_register ? 'RNE '.$company->trade_register : '' }}</div>
</body></html>
