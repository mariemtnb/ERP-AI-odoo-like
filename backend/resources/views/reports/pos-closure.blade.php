@include('reports._fs-style')
@php
  $n = fn ($v) => number_format((float) $v, 3, ',', ' ');
  $methods = ['cash' => 'Espèces (rendu déduit)', 'card' => 'Carte bancaire', 'cheque' => 'Chèque'];
  $counts = ['sales' => 'Tickets de vente', 'refunds' => 'Tickets de remboursement', 'copies' => 'Copies', 'training' => 'Tickets de formation', 'proforma' => 'Tickets pro-forma'];
  $pad = fn ($s) => str_pad((string) $s, 8, '0', STR_PAD_LEFT);
@endphp
<h1>@tb('Rapport de clôture n° {a}', $closure->seq)</h1>
<div class="sub">@t('Journée du {a}', $closure->business_date->format('d/m/Y')) — @t('tickets {a} à {b}', $pad($r['first_ticket']), $pad($r['last_ticket'])) —
  @t('clôturée le {a}{b}', $closure->closed_at->copy()->setTimezone('Africa/Tunis')->format('d/m/Y à H:i'), $closure->user_id ? '' : ' '.\App\Support\PrintLang::text('(automatique)'))</div>
<table class="g">
  <tr class="sec"><td colspan="2">@t('Ventes de la journée (TND)')</td></tr>
  <tr><td>@t('Ventes TTC')</td><td class="r">{{ $n($r['sales']) }}</td></tr>
  <tr><td>@t('Remboursements TTC')</td><td class="r">{{ $n($r['refunds']) }}</td></tr>
  <tr class="tot"><td>@t('Net TTC')</td><td class="r">{{ $n($r['net']) }}</td></tr>
  <tr><td>@t('Net HT')</td><td class="r">{{ $n($r['net_ht']) }}</td></tr>
  @if ((float) $r['fodec'])<tr><td>@t('FODEC')</td><td class="r">{{ $n($r['fodec']) }}</td></tr>@endif
  @if ((float) $r['duty'])<tr><td>@t('Droit de consommation')</td><td class="r">{{ $n($r['duty']) }}</td></tr>@endif
  @foreach ($r['taxes'] as $t)<tr><td>@t('TVA {a} % sur {b}', (float) $t['rate'], $n($t['base']))</td><td class="r">{{ $n($t['amount']) }}</td></tr>@endforeach
  <tr><td>@t('Remises accordées (TTC)')</td><td class="r">{{ $n($r['discounts']) }}</td></tr>
  <tr class="sec"><td colspan="2">@t('Recettes par mode de paiement')</td></tr>
  @foreach ($r['payments'] as $p)<tr><td>@t($methods[$p['method']] ?? $p['method'])</td><td class="r">{{ $n($p['amount']) }}</td></tr>@endforeach
  <tr class="sec"><td colspan="2">@t('Par agent')</td></tr>
  @foreach ($r['agents'] as $a)<tr><td>{{ $a['agent'] }} ({{ $a['tickets'] }})</td><td class="r">{{ $n($a['total']) }}</td></tr>@endforeach
  <tr class="sec"><td colspan="2">@t('Nombre de tickets')</td></tr>
  @foreach ($counts as $k => $label)<tr><td>@t($label)</td><td class="r">{{ $r['counts'][$k] }}</td></tr>@endforeach
  <tr class="tot"><td>@t('Total cumulé depuis la mise en service')</td><td class="r">{{ $n($r['perpetual_total']) }}</td></tr>
</table>
<p class="muted">@t('Les copies, les tickets de formation et les pro-forma ne sont pas comptés dans les montants').<br>@t('Empreinte SHA-256') : {{ $closure->hash }}</p>
