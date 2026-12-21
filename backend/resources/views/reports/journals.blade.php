@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>JOURNAUX</h1><div class="sub">Du {{ \Carbon\Carbon::parse($d['from'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($d['to'])->format('d/m/Y') }}</div>
@foreach ($d['journals'] as $j)
<table class="g" style="margin-bottom:8px">
  <tr class="sec"><td colspan="5">Journal {{ $j['code'] }} {{ $j['name'] ? '— '.$j['name'] : '' }}</td></tr>
  <tr><th style="width:11%">Date</th><th style="width:13%">Pièce</th><th>Compte / libellé</th><th class="r" style="width:13%">Débit</th><th class="r" style="width:13%">Crédit</th></tr>
  @foreach ($j['entries'] as $e)
    @foreach ($e['lines'] as $i => $l)
      <tr><td>{{ $i === 0 ? \Carbon\Carbon::parse($e['date'])->format('d/m/Y') : '' }}</td><td>{{ $i === 0 ? $e['number'] : '' }}</td>
        <td>{{ $l['account'] }} {{ $l['name'] }}<span class="muted"> {{ $l['label'] ?: ($i === 0 ? $e['memo'] : '') }}</span></td>
        <td class="r">{{ $l['debit'] ? $f($l['debit']) : '' }}</td><td class="r">{{ $l['credit'] ? $f($l['credit']) : '' }}</td></tr>
    @endforeach
  @endforeach
  <tr class="tot"><td colspan="3">Total du journal</td><td class="r">{{ $f($j['total_debit']) }}</td><td class="r">{{ $f($j['total_credit']) }}</td></tr>
</table>
@endforeach
</body></html>
