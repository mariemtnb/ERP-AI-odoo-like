@include('reports._fs-style')
@php
  $n = fn ($v) => number_format((float) $v, 3, ',', ' ');
  $methods = ['cash' => 'Espèces (rendu déduit)', 'card' => 'Carte bancaire', 'cheque' => 'Chèque'];
  $counts = ['sales' => 'Tickets de vente', 'refunds' => 'Tickets de remboursement', 'copies' => 'Copies', 'training' => 'Tickets de formation', 'proforma' => 'Tickets pro-forma'];
  $pad = fn ($s) => str_pad((string) $s, 8, '0', STR_PAD_LEFT);
@endphp
<h1>Rapport de clôture n° {{ $closure->seq }}</h1>
<div class="sub">Journée du {{ $closure->business_date->format('d/m/Y') }} — tickets {{ $pad($r['first_ticket']) }} à {{ $pad($r['last_ticket']) }} —
  clôturée le {{ $closure->closed_at->copy()->setTimezone('Africa/Tunis')->format('d/m/Y à H:i') }}{{ $closure->user_id ? '' : ' (automatique)' }}</div>
<table class="g">
  <tr class="sec"><td colspan="2">Ventes de la journée (TND)</td></tr>
  <tr><td>Ventes TTC</td><td class="r">{{ $n($r['sales']) }}</td></tr>
  <tr><td>Remboursements TTC</td><td class="r">{{ $n($r['refunds']) }}</td></tr>
  <tr class="tot"><td>Net TTC</td><td class="r">{{ $n($r['net']) }}</td></tr>
  <tr><td>Net HT</td><td class="r">{{ $n($r['net_ht']) }}</td></tr>
  @if ((float) $r['fodec'])<tr><td>FODEC</td><td class="r">{{ $n($r['fodec']) }}</td></tr>@endif
  @if ((float) $r['duty'])<tr><td>Droit de consommation</td><td class="r">{{ $n($r['duty']) }}</td></tr>@endif
  @foreach ($r['taxes'] as $t)<tr><td>TVA {{ (float) $t['rate'] }} % sur {{ $n($t['base']) }}</td><td class="r">{{ $n($t['amount']) }}</td></tr>@endforeach
  <tr><td>Remises accordées (TTC)</td><td class="r">{{ $n($r['discounts']) }}</td></tr>
  <tr class="sec"><td colspan="2">Recettes par mode de paiement</td></tr>
  @foreach ($r['payments'] as $p)<tr><td>{{ $methods[$p['method']] ?? $p['method'] }}</td><td class="r">{{ $n($p['amount']) }}</td></tr>@endforeach
  <tr class="sec"><td colspan="2">Par agent</td></tr>
  @foreach ($r['agents'] as $a)<tr><td>{{ $a['agent'] }} ({{ $a['tickets'] }})</td><td class="r">{{ $n($a['total']) }}</td></tr>@endforeach
  <tr class="sec"><td colspan="2">Nombre de tickets</td></tr>
  @foreach ($counts as $k => $label)<tr><td>{{ $label }}</td><td class="r">{{ $r['counts'][$k] }}</td></tr>@endforeach
  <tr class="tot"><td>Total cumulé depuis la mise en service</td><td class="r">{{ $n($r['perpetual_total']) }}</td></tr>
</table>
<p class="muted">Les copies, les tickets de formation et les pro-forma ne sont pas comptés dans les montants.<br>Empreinte SHA-256 : {{ $closure->hash }}</p>
