@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $t = array_map(fn ($s) => \App\Support\PrintLang::paragraphs($s), $d['texts']); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; } h2 { font-size: 11px; margin: 14px 0 4px; } .txt { line-height: 1.45; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('NOTES AUX ÉTATS FINANCIERS')</h1>
<div class="sub">@t('Exercice clos le {a}', \Carbon\Carbon::parse($d['end'])->format('d/m/Y'))</div>

<h2>@tb('1. Référentiel comptable')</h2><div class="txt">{!! $t['basis'] !!}</div>
<h2>@tb('2. Principes et méthodes comptables')</h2><div class="txt">{!! $t['policies'] !!}</div>
@if (trim($t['key_events']) !== '')<h2>@tb('3. Faits marquants de l\'exercice')</h2><div class="txt">{!! $t['key_events'] !!}</div>@endif

<h2>@tb('4. Immobilisations et amortissements')</h2>
<table class="g">
  <tr><th>@tb('Désignation')</th><th class="r">@tb('Brut ouverture')</th><th class="r">@tb('Acquisitions')</th><th class="r">@tb('Cessions')</th><th class="r">@tb('Brut clôture')</th><th class="r">@tb('Amort. ouverture')</th><th class="r">@tb('Dotations')</th><th class="r">@tb('Amort. clôture')</th><th class="r">@tb('VNC')</th></tr>
  @forelse ($d['fixed_assets']['rows'] as $a)
    <tr><td>{{ $a['name'] }} <span class="muted">{{ $a['category'] }}</span></td><td class="r">{{ $f($a['gross_open']) }}</td><td class="r">{{ $f($a['additions']) }}</td><td class="r">{{ $f($a['disposals']) }}</td><td class="r">{{ $f($a['gross_close']) }}</td><td class="r">{{ $f($a['dep_open']) }}</td><td class="r">{{ $f($a['dep_year']) }}</td><td class="r">{{ $f($a['dep_close']) }}</td><td class="r">{{ $f($a['net']) }}</td></tr>
  @empty <tr><td colspan="9" class="muted">@t('Aucune immobilisation').</td></tr> @endforelse
  @php $x = $d['fixed_assets']['total']; @endphp
  <tr class="tot"><td>@t('Total')</td><td class="r">{{ $f($x['gross_open']) }}</td><td class="r">{{ $f($x['additions']) }}</td><td class="r">{{ $f($x['disposals']) }}</td><td class="r">{{ $f($x['gross_close']) }}</td><td class="r">{{ $f($x['dep_open']) }}</td><td class="r">{{ $f($x['dep_year']) }}</td><td class="r">{{ $f($x['dep_close']) }}</td><td class="r">{{ $f($x['net']) }}</td></tr>
</table>

<h2>@tb('5. Provisions')</h2>
<table class="g"><tr><th style="width:10%">@tb('Compte')</th><th>@tb('Intitulé')</th><th class="r">@tb('Ouverture')</th><th class="r">@tb('Variation')</th><th class="r">@tb('Clôture')</th></tr>
@forelse ($d['provisions'] as $p)<tr><td>{{ $p['code'] }}</td><td>@t(\App\Support\PrintLang::account($p['name']))</td><td class="r">{{ $f($p['open']) }}</td><td class="r">{{ $f($p['change']) }}</td><td class="r">{{ $f($p['close']) }}</td></tr>
@empty<tr><td colspan="5" class="muted">@t('Aucune provision').</td></tr>@endforelse</table>

<h2>@tb('6. Emprunts et dettes de leasing par échéance')</h2>
<table class="g"><tr><th>@tb('Contrat')</th><th>@tb('Prêteur')</th><th class="r">@tb('À moins d\'un an')</th><th class="r">@tb('De 1 à 5 ans')</th><th class="r">@tb('À plus de 5 ans')</th><th class="r">@tb('Total')</th></tr>
@forelse ($d['debts'] as $l)<tr><td>{{ $l['number'] }} <span class="muted">@t($l['kind'] === 'leasing' ? 'leasing' : 'emprunt')</span></td><td>{{ $l['lender'] }}</td><td class="r">{{ $f($l['within_one']) }}</td><td class="r">{{ $f($l['one_to_five']) }}</td><td class="r">{{ $f($l['beyond_five']) }}</td><td class="r">{{ $f($l['total']) }}</td></tr>
@empty<tr><td colspan="6" class="muted">@t('Aucun emprunt en cours').</td></tr>@endforelse</table>

<h2>@tb('7. Engagements hors bilan')</h2>
<table class="g"><tr><th>@tb('Nature')</th><th class="r" style="width:20%">@tb('Montant')</th></tr>
<tr><td>@t('Effets escomptés non échus')</td><td class="r">{{ $f($d['commitments']['discounted_bills']) }}</td></tr>
<tr><td>@t('Redevances de leasing restant à payer (TTC)')</td><td class="r">{{ $f($d['commitments']['leasing_rents']) }}</td></tr></table>

<h2>@tb('8. Événements postérieurs à la clôture')</h2><div class="txt">{!! $t['after_closing'] !!}</div>
@if (trim($t['other']) !== '')<h2>@tb('9. Autres informations')</h2><div class="txt">{!! $t['other'] !!}</div>@endif
</body></html>
