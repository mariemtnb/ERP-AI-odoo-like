@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('BILAN')</h1><div class="sub">@t('Arrêté au {a}', \Carbon\Carbon::parse($d['as_of'])->format('d/m/Y')) — @t('modèle NCT 01, montants en dinars')</div>
<table><tr><td style="width:49%;vertical-align:top">
  <table class="g"><tr><th>@tb('ACTIFS')</th><th class="r">@tb('Montant')</th></tr>
    <tr class="sec"><td colspan="2">@t('Actifs non courants')</td></tr>
    @foreach (['intangible','tangible','financial_assets','other_non_current_assets'] as $k)<tr class="ind"><td>@t($d['assets'][$k]['label'])</td><td class="r">{{ $f($d['assets'][$k]['amount']) }}</td></tr>@endforeach
    <tr class="tot"><td>@t('Total des actifs non courants')</td><td class="r">{{ $f($d['groups']['non_current_assets']) }}</td></tr>
    <tr class="sec"><td colspan="2">@t('Actifs courants')</td></tr>
    @foreach (['inventories','receivables','other_current_assets','investments','cash'] as $k)<tr class="ind"><td>@t($d['assets'][$k]['label'])</td><td class="r">{{ $f($d['assets'][$k]['amount']) }}</td></tr>@endforeach
    <tr class="tot"><td>@t('Total des actifs courants')</td><td class="r">{{ $f($d['groups']['current_assets']) }}</td></tr>
    <tr class="tot"><td>@t('TOTAL DES ACTIFS')</td><td class="r">{{ $f($d['total_assets']) }}</td></tr>
  </table>
</td><td style="width:2%"></td><td style="width:49%;vertical-align:top">
  <table class="g"><tr><th>@tb('CAPITAUX PROPRES ET PASSIFS')</th><th class="r">@tb('Montant')</th></tr>
    <tr class="sec"><td colspan="2">@t('Capitaux propres')</td></tr>
    @foreach (['capital','reserves','other_equity','retained','result_pending','result'] as $k)<tr class="ind"><td>@t($d['liabilities'][$k]['label'])</td><td class="r">{{ $f($d['liabilities'][$k]['amount']) }}</td></tr>@endforeach
    <tr class="tot"><td>@t('Total des capitaux propres')</td><td class="r">{{ $f($d['groups']['equity']) }}</td></tr>
    <tr class="sec"><td colspan="2">@t('Passifs non courants')</td></tr>
    @foreach (['loans','provisions'] as $k)<tr class="ind"><td>@t($d['liabilities'][$k]['label'])</td><td class="r">{{ $f($d['liabilities'][$k]['amount']) }}</td></tr>@endforeach
    <tr class="sec"><td colspan="2">@t('Passifs courants')</td></tr>
    @foreach (['suppliers','other_current_liabilities','bank_overdrafts'] as $k)<tr class="ind"><td>@t($d['liabilities'][$k]['label'])</td><td class="r">{{ $f($d['liabilities'][$k]['amount']) }}</td></tr>@endforeach
    <tr class="tot"><td>@t('Total des passifs')</td><td class="r">{{ $f($d['groups']['non_current_liabilities'] + $d['groups']['current_liabilities']) }}</td></tr>
    <tr class="tot"><td>@t('TOTAL DES CAPITAUX PROPRES ET PASSIFS')</td><td class="r">{{ $f($d['total_equity_and_liabilities']) }}</td></tr>
  </table>
</td></tr></table>
@if (abs($d['difference']) > 0.0005)<p class="muted">@t('Écart') : {{ $f($d['difference']) }}</p>@endif
</body></html>
