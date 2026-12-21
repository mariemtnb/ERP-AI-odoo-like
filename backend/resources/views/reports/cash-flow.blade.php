@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $o = $d['operating']; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>ÉTAT DES FLUX DE TRÉSORERIE</h1><div class="sub">Du {{ \Carbon\Carbon::parse($d['from'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($d['to'])->format('d/m/Y') }} — méthode indirecte (modèle autorisé)</div>
<table class="g" style="width:70%;margin:0 auto">
  <tr class="sec"><td colspan="2">Flux de trésorerie liés à l'exploitation</td></tr>
  <tr class="ind"><td>Résultat net</td><td class="r">{{ $f($o['result']) }}</td></tr>
  <tr class="ind"><td>Amortissements et provisions</td><td class="r">{{ $f($o['non_cash']) }}</td></tr>
  <tr class="ind"><td>Variation des stocks</td><td class="r">{{ $f($o['inventories']) }}</td></tr>
  <tr class="ind"><td>Variation des créances clients</td><td class="r">{{ $f($o['receivables']) }}</td></tr>
  <tr class="ind"><td>Variation des autres actifs</td><td class="r">{{ $f($o['other_assets']) }}</td></tr>
  <tr class="ind"><td>Variation des fournisseurs</td><td class="r">{{ $f($o['suppliers']) }}</td></tr>
  <tr class="ind"><td>Variation des autres passifs</td><td class="r">{{ $f($o['other_liabilities']) }}</td></tr>
  <tr class="tot"><td>Flux de trésorerie provenant de l'exploitation</td><td class="r">{{ $f($o['total']) }}</td></tr>
  <tr class="sec"><td colspan="2">Flux de trésorerie liés aux activités d'investissement</td></tr>
  <tr class="ind"><td>Acquisitions / cessions d'immobilisations</td><td class="r">{{ $f($d['investing']['fixed_assets']) }}</td></tr>
  <tr class="tot"><td>Flux de trésorerie affectés aux activités d'investissement</td><td class="r">{{ $f($d['investing']['total']) }}</td></tr>
  <tr class="sec"><td colspan="2">Flux de trésorerie liés aux activités de financement</td></tr>
  <tr class="ind"><td>Emprunts (encaissements − remboursements)</td><td class="r">{{ $f($d['financing']['loans']) }}</td></tr>
  <tr class="ind"><td>Capitaux propres et dividendes</td><td class="r">{{ $f($d['financing']['equity']) }}</td></tr>
  <tr class="tot"><td>Flux de trésorerie provenant des activités de financement</td><td class="r">{{ $f($d['financing']['total']) }}</td></tr>
  <tr class="tot"><td>Variation de trésorerie</td><td class="r">{{ $f($d['net_change']) }}</td></tr>
  <tr class="ind"><td>Trésorerie au début de l'exercice</td><td class="r">{{ $f($d['cash_open']) }}</td></tr>
  <tr class="tot"><td>Trésorerie à la clôture de l'exercice</td><td class="r">{{ $f($d['cash_close']) }}</td></tr>
</table>
</body></html>
