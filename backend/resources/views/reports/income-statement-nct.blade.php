@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('ÉTAT DE RÉSULTAT')</h1>
<div class="sub">@t('Modèle de référence (NCT 01)') — @t('exercice du {a} au {b}', \Carbon\Carbon::parse($d['start'])->format('d/m/Y'), \Carbon\Carbon::parse($d['end'])->format('d/m/Y')) — @t('en dinars')</div>
<table class="g">
  <tr><th style="width:11%">@tb('Code')</th><th>@tb('Rubrique')</th><th class="r" style="width:16%">@tb('Exercice') {{ $d['year'] }}</th><th class="r" style="width:16%">@tb('Exercice') {{ $d['year'] - 1 }}</th></tr>
  @foreach ($d['rows'] as $r)
    <tr class="{{ $r['total'] ? 'tot' : 'ind' }}"><td class="muted">{{ $r['code'] }}</td><td>@t(strtr($r['label'], ['d��' => 'd\'é', '�' => 'é', 'apr�s' => 'après']))</td><td class="r">{{ $f($r['n']) }}</td><td class="r">{{ $f($r['p']) }}</td></tr>
  @endforeach
</table>
<p class="muted" style="margin-top:8px">@t('Codes des rubriques de la liasse fiscale (formulaire F6003). Rubriques sans montant sur les deux exercices omises').</p>
</body></html>
