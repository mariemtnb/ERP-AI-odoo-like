@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ','); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8">
<style>.g th.r { text-align: right; } .foot { position: fixed; bottom: -14px; left: 0; right: 0; font-size: 8px; color: #6b7280; }
h2 { font-size: 11px; margin: 14px 0 4px; }</style>
</head><body>
@include('reports._fs-style')
<div class="foot"><span>@t('Livre d\'inventaire au {a}', \Carbon\Carbon::parse($d['as_of'])->format('d/m/Y'))</span></div>
<h1>@tb('LIVRE D\'INVENTAIRE')</h1><div class="sub">@t('Situation au {a}', \Carbon\Carbon::parse($d['as_of'])->format('d/m/Y'))</div>

<h2>@tb('1. Inventaires physiques de l\'exercice')</h2>
<table class="g"><tr><th>@tb('N°')</th><th>@tb('Dépôt')</th><th>@tb('Date')</th><th class="r">@tb('Excédents')</th><th class="r">@tb('Manquants')</th></tr>
@forelse ($d['counts'] as $c)
  <tr><td>{{ $c['number'] }}</td><td>{{ $c['warehouse'] }}</td><td>{{ \Carbon\Carbon::parse($c['date'])->format('d/m/Y') }}</td><td class="r">{{ $f($c['gain']) }}</td><td class="r">{{ $f($c['loss']) }}</td></tr>
@empty
  <tr><td colspan="5" class="muted">@t('Aucun inventaire physique validé cette année').</td></tr>
@endforelse
</table>

<h2>@tb('2. Stocks (coût moyen pondéré, HT)')</h2>
<table class="g"><tr><th style="width:12%">@tb('Réf').</th><th>@tb('Article')</th><th style="width:7%">@tb('Unité')</th><th class="r" style="width:12%">@tb('Quantité')</th><th class="r" style="width:13%">@tb('Coût unitaire')</th><th class="r" style="width:15%">@tb('Valeur')</th></tr>
@foreach ($d['stocks'] as $s)
  <tr><td>{{ $s['sku'] }}</td><td>{{ $s['name'] }}</td><td>{{ $s['unit'] }}</td><td class="r">{{ $q($s['quantity']) }}</td><td class="r">{{ number_format($s['unit_cost'], 3, ',', ' ') }}</td><td class="r">{{ $f($s['value']) }}</td></tr>
@endforeach
<tr class="tot"><td colspan="5">@t('Total des stocks')</td><td class="r">{{ $f($d['stocks_total']) }}</td></tr>
</table>

<h2>@tb('3. Immobilisations')</h2>
<table class="g"><tr><th>@tb('Désignation')</th><th style="width:14%">@tb('Catégorie')</th><th style="width:11%">@tb('Acquisition')</th><th class="r" style="width:14%">@tb('Valeur brute')</th><th class="r" style="width:14%">@tb('Amortissements')</th><th class="r" style="width:14%">@tb('VNC')</th></tr>
@forelse ($d['assets'] as $a)
  <tr><td>{{ $a['name'] }}</td><td>{{ $a['category'] }}</td><td>{{ $a['acquired'] ? \Carbon\Carbon::parse($a['acquired'])->format('d/m/Y') : '' }}</td><td class="r">{{ $f($a['cost']) }}</td><td class="r">{{ $f($a['depreciation']) }}</td><td class="r">{{ $f($a['net']) }}</td></tr>
@empty
  <tr><td colspan="6" class="muted">@t('Aucune immobilisation').</td></tr>
@endforelse
<tr class="tot"><td colspan="3">@t('Total')</td><td class="r">{{ $f($d['assets_total']['cost']) }}</td><td class="r">{{ $f($d['assets_total']['depreciation']) }}</td><td class="r">{{ $f($d['assets_total']['net']) }}</td></tr>
</table>

<h2>@tb('4. Créances clients')</h2>
<table class="g"><tr><th>@tb('Client')</th><th class="r" style="width:18%">@tb('Solde')</th></tr>
@forelse ($d['customers'] as $c)<tr><td>{{ $c['name'] }}</td><td class="r">{{ $f($c['balance']) }}</td></tr>
@empty<tr><td colspan="2" class="muted">@t('Aucun solde').</td></tr>@endforelse
<tr class="tot"><td>@t('Total')</td><td class="r">{{ $f($d['customers_total']) }}</td></tr></table>

<h2>@tb('5. Dettes fournisseurs')</h2>
<table class="g"><tr><th>@tb('Fournisseur')</th><th class="r" style="width:18%">@tb('Solde')</th></tr>
@forelse ($d['suppliers'] as $s)<tr><td>{{ $s['name'] }}</td><td class="r">{{ $f($s['balance']) }}</td></tr>
@empty<tr><td colspan="2" class="muted">@t('Aucun solde').</td></tr>@endforelse
<tr class="tot"><td>@t('Total')</td><td class="r">{{ $f($d['suppliers_total']) }}</td></tr></table>

<h2>@tb('6. Balance des comptes')</h2>
<table class="g"><tr><th style="width:10%">@tb('Compte')</th><th>@tb('Intitulé')</th><th class="r" style="width:15%">@tb('Débit')</th><th class="r" style="width:15%">@tb('Crédit')</th><th class="r" style="width:15%">@tb('Solde')</th></tr>
@foreach ($d['balance']['rows'] as $r)
  <tr><td>{{ $r['code'] }}</td><td>@t(\App\Support\PrintLang::account($r['name']))</td><td class="r">{{ $f($r['debit']) }}</td><td class="r">{{ $f($r['credit']) }}</td><td class="r">{{ $f($r['balance']) }}</td></tr>
@endforeach
<tr class="tot"><td colspan="2">@t('Totaux')</td><td class="r">{{ $f($d['balance']['total_debit']) }}</td><td class="r">{{ $f($d['balance']['total_credit']) }}</td><td></td></tr>
</table>
<p class="muted" style="margin-top:10px">@t('Stocks recalculés à la date à partir des mouvements postérieurs et valorisés au coût moyen pondéré courant (HT).')</p>
</body></html>
