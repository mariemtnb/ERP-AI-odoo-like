@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ','); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8">
<style>.g th.r { text-align: right; } .foot { position: fixed; bottom: -14px; left: 0; right: 0; font-size: 8px; color: #6b7280; }
h2 { font-size: 11px; margin: 14px 0 4px; }</style>
</head><body>
@include('reports._fs-style')
<div class="foot"><span>Livre d'inventaire au {{ \Carbon\Carbon::parse($d['as_of'])->format('d/m/Y') }}</span></div>
<h1>LIVRE D'INVENTAIRE</h1><div class="sub">Situation au {{ \Carbon\Carbon::parse($d['as_of'])->format('d/m/Y') }}</div>

<h2>1. Inventaires physiques de l'exercice</h2>
<table class="g"><tr><th>N°</th><th>Dépôt</th><th>Date</th><th class="r">Excédents</th><th class="r">Manquants</th></tr>
@forelse ($d['counts'] as $c)
  <tr><td>{{ $c['number'] }}</td><td>{{ $c['warehouse'] }}</td><td>{{ \Carbon\Carbon::parse($c['date'])->format('d/m/Y') }}</td><td class="r">{{ $f($c['gain']) }}</td><td class="r">{{ $f($c['loss']) }}</td></tr>
@empty
  <tr><td colspan="5" class="muted">Aucun inventaire physique validé cette année.</td></tr>
@endforelse
</table>

<h2>2. Stocks (coût moyen pondéré, HT)</h2>
<table class="g"><tr><th style="width:12%">Réf.</th><th>Article</th><th style="width:7%">Unité</th><th class="r" style="width:12%">Quantité</th><th class="r" style="width:13%">Coût unitaire</th><th class="r" style="width:15%">Valeur</th></tr>
@foreach ($d['stocks'] as $s)
  <tr><td>{{ $s['sku'] }}</td><td>{{ $s['name'] }}</td><td>{{ $s['unit'] }}</td><td class="r">{{ $q($s['quantity']) }}</td><td class="r">{{ number_format($s['unit_cost'], 3, ',', ' ') }}</td><td class="r">{{ $f($s['value']) }}</td></tr>
@endforeach
<tr class="tot"><td colspan="5">Total des stocks</td><td class="r">{{ $f($d['stocks_total']) }}</td></tr>
</table>

<h2>3. Immobilisations</h2>
<table class="g"><tr><th>Désignation</th><th style="width:14%">Catégorie</th><th style="width:11%">Acquisition</th><th class="r" style="width:14%">Valeur brute</th><th class="r" style="width:14%">Amortissements</th><th class="r" style="width:14%">VNC</th></tr>
@forelse ($d['assets'] as $a)
  <tr><td>{{ $a['name'] }}</td><td>{{ $a['category'] }}</td><td>{{ $a['acquired'] ? \Carbon\Carbon::parse($a['acquired'])->format('d/m/Y') : '' }}</td><td class="r">{{ $f($a['cost']) }}</td><td class="r">{{ $f($a['depreciation']) }}</td><td class="r">{{ $f($a['net']) }}</td></tr>
@empty
  <tr><td colspan="6" class="muted">Aucune immobilisation.</td></tr>
@endforelse
<tr class="tot"><td colspan="3">Total</td><td class="r">{{ $f($d['assets_total']['cost']) }}</td><td class="r">{{ $f($d['assets_total']['depreciation']) }}</td><td class="r">{{ $f($d['assets_total']['net']) }}</td></tr>
</table>

<h2>4. Créances clients</h2>
<table class="g"><tr><th>Client</th><th class="r" style="width:18%">Solde</th></tr>
@forelse ($d['customers'] as $c)<tr><td>{{ $c['name'] }}</td><td class="r">{{ $f($c['balance']) }}</td></tr>
@empty<tr><td colspan="2" class="muted">Aucun solde.</td></tr>@endforelse
<tr class="tot"><td>Total</td><td class="r">{{ $f($d['customers_total']) }}</td></tr></table>

<h2>5. Dettes fournisseurs</h2>
<table class="g"><tr><th>Fournisseur</th><th class="r" style="width:18%">Solde</th></tr>
@forelse ($d['suppliers'] as $s)<tr><td>{{ $s['name'] }}</td><td class="r">{{ $f($s['balance']) }}</td></tr>
@empty<tr><td colspan="2" class="muted">Aucun solde.</td></tr>@endforelse
<tr class="tot"><td>Total</td><td class="r">{{ $f($d['suppliers_total']) }}</td></tr></table>

<h2>6. Balance des comptes</h2>
<table class="g"><tr><th style="width:10%">Compte</th><th>Intitulé</th><th class="r" style="width:15%">Débit</th><th class="r" style="width:15%">Crédit</th><th class="r" style="width:15%">Solde</th></tr>
@foreach ($d['balance']['rows'] as $r)
  <tr><td>{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td class="r">{{ $f($r['debit']) }}</td><td class="r">{{ $f($r['credit']) }}</td><td class="r">{{ $f($r['balance']) }}</td></tr>
@endforeach
<tr class="tot"><td colspan="2">Totaux</td><td class="r">{{ $f($d['balance']['total_debit']) }}</td><td class="r">{{ $f($d['balance']['total_credit']) }}</td><td></td></tr>
</table>
<p class="muted" style="margin-top:10px">Stocks recalculés à la date à partir des mouvements postérieurs et valorisés au coût moyen pondéré courant (HT).</p>
</body></html>
