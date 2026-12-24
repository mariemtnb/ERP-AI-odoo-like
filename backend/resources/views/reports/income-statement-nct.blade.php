@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>ÉTAT DE RÉSULTAT</h1>
<div class="sub">Modèle de référence (NCT 01) — exercice du {{ \Carbon\Carbon::parse($d['start'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($d['end'])->format('d/m/Y') }} — en dinars</div>
<table class="g">
  <tr><th style="width:11%">Code</th><th>Rubrique</th><th class="r" style="width:16%">Exercice {{ $d['year'] }}</th><th class="r" style="width:16%">Exercice {{ $d['year'] - 1 }}</th></tr>
  @foreach ($d['rows'] as $r)
    <tr class="{{ $r['total'] ? 'tot' : 'ind' }}"><td class="muted">{{ $r['code'] }}</td><td>{{ $r['label'] }}</td><td class="r">{{ $f($r['n']) }}</td><td class="r">{{ $f($r['p']) }}</td></tr>
  @endforeach
</table>
<p class="muted" style="margin-top:8px">Codes des rubriques de la liasse fiscale (formulaire F6003). Rubriques sans montant sur les deux exercices omises.</p>
</body></html>
