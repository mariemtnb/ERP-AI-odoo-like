@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>GRAND LIVRE</h1><div class="sub">Du {{ \Carbon\Carbon::parse($d['from'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($d['to'])->format('d/m/Y') }}</div>
@foreach ($d['accounts'] as $a)
<table class="g" style="margin-bottom:8px">
  <tr class="sec"><td colspan="7">{{ $a['code'] }} — {{ $a['name'] }}</td></tr>
  <tr><th style="width:11%">Date</th><th style="width:13%">Pièce</th><th>Libellé</th><th class="r" style="width:12%">Débit</th><th class="r" style="width:12%">Crédit</th><th class="r" style="width:13%">Solde</th><th style="width:5%">Let.</th></tr>
  <tr><td></td><td></td><td class="muted">Solde à nouveau</td><td></td><td></td><td class="r">{{ $f($a['opening']) }}</td><td></td></tr>
  @foreach ($a['lines'] as $l)
    <tr><td>{{ \Carbon\Carbon::parse($l['date'])->format('d/m/Y') }}</td><td>{{ $l['number'] }}</td><td>{{ $l['label'] }}</td>
      <td class="r">{{ $l['debit'] ? $f($l['debit']) : '' }}</td><td class="r">{{ $l['credit'] ? $f($l['credit']) : '' }}</td><td class="r">{{ $f($l['balance']) }}</td><td>{{ $l['lettering'] }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="3">Total</td><td class="r">{{ $f($a['total_debit']) }}</td><td class="r">{{ $f($a['total_credit']) }}</td><td class="r">{{ $f($a['closing']) }}</td><td></td></tr>
</table>
@endforeach
</body></html>
