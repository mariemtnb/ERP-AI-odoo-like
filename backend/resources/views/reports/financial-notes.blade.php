@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $t = $d['texts']; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; } h2 { font-size: 11px; margin: 14px 0 4px; } p.txt { white-space: pre-line; line-height: 1.45; }</style></head><body>
@include('reports._fs-style')
<h1>NOTES AUX ÉTATS FINANCIERS</h1>
<div class="sub">Exercice clos le {{ \Carbon\Carbon::parse($d['end'])->format('d/m/Y') }}</div>

<h2>1. Référentiel comptable</h2><p class="txt">{{ $t['basis'] }}</p>
<h2>2. Principes et méthodes comptables</h2><p class="txt">{{ $t['policies'] }}</p>
@if (trim($t['key_events']) !== '')<h2>3. Faits marquants de l'exercice</h2><p class="txt">{{ $t['key_events'] }}</p>@endif

<h2>4. Immobilisations et amortissements</h2>
<table class="g">
  <tr><th>Désignation</th><th class="r">Brut ouverture</th><th class="r">Acquisitions</th><th class="r">Cessions</th><th class="r">Brut clôture</th><th class="r">Amort. ouverture</th><th class="r">Dotations</th><th class="r">Amort. clôture</th><th class="r">VNC</th></tr>
  @forelse ($d['fixed_assets']['rows'] as $a)
    <tr><td>{{ $a['name'] }} <span class="muted">{{ $a['category'] }}</span></td><td class="r">{{ $f($a['gross_open']) }}</td><td class="r">{{ $f($a['additions']) }}</td><td class="r">{{ $f($a['disposals']) }}</td><td class="r">{{ $f($a['gross_close']) }}</td><td class="r">{{ $f($a['dep_open']) }}</td><td class="r">{{ $f($a['dep_year']) }}</td><td class="r">{{ $f($a['dep_close']) }}</td><td class="r">{{ $f($a['net']) }}</td></tr>
  @empty <tr><td colspan="9" class="muted">Aucune immobilisation.</td></tr> @endforelse
  @php $x = $d['fixed_assets']['total']; @endphp
  <tr class="tot"><td>Total</td><td class="r">{{ $f($x['gross_open']) }}</td><td class="r">{{ $f($x['additions']) }}</td><td class="r">{{ $f($x['disposals']) }}</td><td class="r">{{ $f($x['gross_close']) }}</td><td class="r">{{ $f($x['dep_open']) }}</td><td class="r">{{ $f($x['dep_year']) }}</td><td class="r">{{ $f($x['dep_close']) }}</td><td class="r">{{ $f($x['net']) }}</td></tr>
</table>

<h2>5. Provisions</h2>
<table class="g"><tr><th style="width:10%">Compte</th><th>Intitulé</th><th class="r">Ouverture</th><th class="r">Variation</th><th class="r">Clôture</th></tr>
@forelse ($d['provisions'] as $p)<tr><td>{{ $p['code'] }}</td><td>{{ $p['name'] }}</td><td class="r">{{ $f($p['open']) }}</td><td class="r">{{ $f($p['change']) }}</td><td class="r">{{ $f($p['close']) }}</td></tr>
@empty<tr><td colspan="5" class="muted">Aucune provision.</td></tr>@endforelse</table>

<h2>6. Emprunts et dettes de leasing par échéance</h2>
<table class="g"><tr><th>Contrat</th><th>Prêteur</th><th class="r">À moins d'un an</th><th class="r">De 1 à 5 ans</th><th class="r">À plus de 5 ans</th><th class="r">Total</th></tr>
@forelse ($d['debts'] as $l)<tr><td>{{ $l['number'] }} <span class="muted">{{ $l['kind'] === 'leasing' ? 'leasing' : 'emprunt' }}</span></td><td>{{ $l['lender'] }}</td><td class="r">{{ $f($l['within_one']) }}</td><td class="r">{{ $f($l['one_to_five']) }}</td><td class="r">{{ $f($l['beyond_five']) }}</td><td class="r">{{ $f($l['total']) }}</td></tr>
@empty<tr><td colspan="6" class="muted">Aucun emprunt en cours.</td></tr>@endforelse</table>

<h2>7. Engagements hors bilan</h2>
<table class="g"><tr><th>Nature</th><th class="r" style="width:20%">Montant</th></tr>
<tr><td>Effets escomptés non échus</td><td class="r">{{ $f($d['commitments']['discounted_bills']) }}</td></tr>
<tr><td>Redevances de leasing restant à payer (TTC)</td><td class="r">{{ $f($d['commitments']['leasing_rents']) }}</td></tr></table>

<h2>8. Événements postérieurs à la clôture</h2><p class="txt">{{ $t['after_closing'] }}</p>
@if (trim($t['other']) !== '')<h2>9. Autres informations</h2><p class="txt">{{ $t['other'] }}</p>@endif
</body></html>
