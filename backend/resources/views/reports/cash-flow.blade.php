@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $o = $d['operating']; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('ÉTAT DES FLUX DE TRÉSORERIE')</h1><div class="sub">@t('Du {a} au {b}', \Carbon\Carbon::parse($d['from'])->format('d/m/Y'), \Carbon\Carbon::parse($d['to'])->format('d/m/Y')) — @t('méthode indirecte (modèle autorisé)')</div>
<table class="g" style="width:70%;margin:0 auto">
  <tr class="sec"><td colspan="2">@t('Flux de trésorerie liés à l\'exploitation')</td></tr>
  <tr class="ind"><td>@t('Résultat net')</td><td class="r">{{ $f($o['result']) }}</td></tr>
  <tr class="ind"><td>@t('Amortissements et provisions')</td><td class="r">{{ $f($o['non_cash']) }}</td></tr>
  <tr class="ind"><td>@t('Variation des stocks')</td><td class="r">{{ $f($o['inventories']) }}</td></tr>
  <tr class="ind"><td>@t('Variation des créances clients')</td><td class="r">{{ $f($o['receivables']) }}</td></tr>
  <tr class="ind"><td>@t('Variation des autres actifs')</td><td class="r">{{ $f($o['other_assets']) }}</td></tr>
  <tr class="ind"><td>@t('Variation des fournisseurs')</td><td class="r">{{ $f($o['suppliers']) }}</td></tr>
  <tr class="ind"><td>@t('Variation des autres passifs')</td><td class="r">{{ $f($o['other_liabilities']) }}</td></tr>
  <tr class="tot"><td>@t('Flux de trésorerie provenant de l\'exploitation')</td><td class="r">{{ $f($o['total']) }}</td></tr>
  <tr class="sec"><td colspan="2">@t('Flux de trésorerie liés aux activités d\'investissement')</td></tr>
  <tr class="ind"><td>@t('Acquisitions / cessions d\'immobilisations')</td><td class="r">{{ $f($d['investing']['fixed_assets']) }}</td></tr>
  <tr class="tot"><td>@t('Flux de trésorerie affectés aux activités d\'investissement')</td><td class="r">{{ $f($d['investing']['total']) }}</td></tr>
  <tr class="sec"><td colspan="2">@t('Flux de trésorerie liés aux activités de financement')</td></tr>
  <tr class="ind"><td>@t('Emprunts (encaissements − remboursements)')</td><td class="r">{{ $f($d['financing']['loans']) }}</td></tr>
  <tr class="ind"><td>@t('Capitaux propres et dividendes')</td><td class="r">{{ $f($d['financing']['equity']) }}</td></tr>
  <tr class="tot"><td>@t('Flux de trésorerie provenant des activités de financement')</td><td class="r">{{ $f($d['financing']['total']) }}</td></tr>
  <tr class="tot"><td>@t('Variation de trésorerie')</td><td class="r">{{ $f($d['net_change']) }}</td></tr>
  <tr class="ind"><td>@t('Trésorerie au début de l\'exercice')</td><td class="r">{{ $f($d['cash_open']) }}</td></tr>
  <tr class="tot"><td>@t('Trésorerie à la clôture de l\'exercice')</td><td class="r">{{ $f($d['cash_close']) }}</td></tr>
</table>
</body></html>
