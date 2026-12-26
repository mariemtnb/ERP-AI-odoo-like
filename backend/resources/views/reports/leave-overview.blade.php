@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $n = fn ($x) => (float) $x ? rtrim(rtrim(number_format((float) $x, 2, ',', ' '), '0'), ',') : '—'; $day = fn ($x) => $x ? \Carbon\Carbon::parse($x)->format('d/m/Y') : '—'; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('ÉTAT DES CONGÉS')</h1><div class="sub">@t('Situation au {a}', $day($d['as_of']))</div>
<table class="g">
  <tr><th>@tb('Matricule')</th><th>@tb('Nom et prénom')</th><th>@tb('Service')</th><th class="r">@tb('Report')</th><th class="r">@tb('Acquis')</th><th class="r">@tb('Pris')</th><th class="r">@tb('Solde')</th><th class="r">@tb('En attente')</th><th class="r">@tb('Maladie')</th><th class="r">@tb('Sans solde')</th><th>@tb('Prochain congé')</th><th class="r">@tb('Valeur du solde (TND)')</th></tr>
  @foreach ($d['rows'] as $r)
    <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td>{{ $r['department'] ?: '—' }}</td><td class="r">{{ $n($r['opening']) }}</td><td class="r">{{ $n($r['accrued']) }}</td><td class="r">{{ $n($r['used']) }}</td><td class="r"><strong>{{ $n($r['remaining']) }}</strong></td>
      <td class="r">{{ $n($r['pending']) }}</td><td class="r">{{ $n($r['sick']) }}</td><td class="r">{{ $n($r['unpaid']) }}</td><td>{{ $day($r['next_start']) }}</td><td class="r">{{ $f($r['value']) }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="3">@t('Total')</td>@foreach (['opening', 'accrued', 'used', 'remaining', 'pending', 'sick', 'unpaid'] as $k)<td class="r">{{ $n($d['totals'][$k]) }}</td>@endforeach<td></td><td class="r">{{ $f($d['totals']['value']) }}</td></tr>
</table>
</body></html>
