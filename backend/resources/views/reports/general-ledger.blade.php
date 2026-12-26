@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('GRAND LIVRE')</h1><div class="sub">@t('Du {a} au {b}', \Carbon\Carbon::parse($d['from'])->format('d/m/Y'), \Carbon\Carbon::parse($d['to'])->format('d/m/Y'))</div>
@foreach ($d['accounts'] as $a)
<table class="g" style="margin-bottom:8px">
  <tr class="sec"><td colspan="7">{{ $a['code'] }} — @t(\App\Support\PrintLang::account($a['name']))</td></tr>
  <tr><th style="width:11%">@tb('Date')</th><th style="width:13%">@tb('Pièce')</th><th>@tb('Libellé')</th><th class="r" style="width:12%">@tb('Débit')</th><th class="r" style="width:12%">@tb('Crédit')</th><th class="r" style="width:13%">@tb('Solde')</th><th style="width:5%">@tb('Let').</th></tr>
  <tr><td></td><td></td><td class="muted">@t('Solde à nouveau')</td><td></td><td></td><td class="r">{{ $f($a['opening']) }}</td><td></td></tr>
  @foreach ($a['lines'] as $l)
    <tr><td>{{ \Carbon\Carbon::parse($l['date'])->format('d/m/Y') }}</td><td>{{ $l['number'] }}</td><td>{{ $l['label'] }}</td>
      <td class="r">{{ $l['debit'] ? $f($l['debit']) : '' }}</td><td class="r">{{ $l['credit'] ? $f($l['credit']) : '' }}</td><td class="r">{{ $f($l['balance']) }}</td><td>{{ $l['lettering'] }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="3">@t('Total')</td><td class="r">{{ $f($a['total_debit']) }}</td><td class="r">{{ $f($a['total_credit']) }}</td><td class="r">{{ $f($a['closing']) }}</td><td></td></tr>
</table>
@endforeach
</body></html>
