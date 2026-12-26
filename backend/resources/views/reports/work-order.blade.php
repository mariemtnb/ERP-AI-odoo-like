@php
  use App\Support\ActivityLabels as L;
  $q = fn ($n) => L::show($n, 'qty'); $m = fn ($n) => L::show($n, 'money'); $day = fn ($x) => L::show($x, 'date');
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.box td { border: 1px solid #9ca3af; height: 60px; vertical-align: top; padding: 5px; width: 50%; } h2 { font-size: 11px; margin: 12px 0 3px; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('ORDRE DE FABRICATION')</h1><div class="sub">@t('N° {a}', $w['number']) · @t(L::WORDS['wo_status'][$w['status']])</div>
<table class="g">
  <tr><th style="width:20%">@tb('Produit')</th><td><strong>{{ $w['product_name'] }}</strong></td><th style="width:20%">@tb('Quantité à produire')</th><td><strong>{{ $q($w['quantity']) }}</strong></td></tr>
  <tr><th>@tb('Début prévu')</th><td>{{ $day($w['planned_start']) }}</td><th>@tb('Fin prévue')</th><td>{{ $day($w['planned_end']) }}</td></tr>
  <tr><th>@tb('Atelier')</th><td>{{ $w['workshop'] ?: '—' }}</td><th>@tb('Machine')</th><td>{{ $w['equipment_name'] ?? '—' }}</td></tr>
  <tr><th>@tb('Responsable')</th><td>{{ $w['employee_name'] ?? '—' }}</td><th>@tb('Priorité')</th><td>@t(L::WORDS['priority'][$w['priority']])</td></tr>
  @if ($w['notes'])<tr><th>@tb('Consignes')</th><td colspan="3">{{ $w['notes'] }}</td></tr>@endif
</table>
<h2>@t('Matières à sortir du stock')</h2>
<table class="g"><tr><th>@tb('Référence')</th><th>@tb('Désignation')</th><th class="r">@tb('Quantité')</th><th class="r">@tb('En stock')</th><th style="width:16%">@tb('Quantité sortie')</th></tr>
  @foreach ($w['requirements'] as $r)<tr><td>{{ $r['sku'] }}</td><td>{{ $r['name'] }}</td><td class="r">{{ $q($r['required']) }}</td><td class="r">{{ $q($r['in_stock']) }}</td><td></td></tr>@endforeach
</table>
@if ($w['steps'])
<h2>@t('Étapes')</h2>
<table class="g"><tr><th style="width:5%">#</th><th>@tb('Étape')</th><th class="r">@tb('Durée prévue (min)')</th><th>@tb('Faite le')</th><th style="width:24%">@tb('Par')</th></tr>
  @foreach ($w['steps'] as $s)<tr><td>{{ $loop->iteration }}</td><td>{{ $s['name'] }}</td><td class="r">{{ $q($s['minutes'] ?? null) }}</td><td>{{ ! empty($s['done_at']) ? \Carbon\Carbon::parse($s['done_at'])->format('d/m/Y H:i') : '' }}</td><td>{{ $s['done_by'] ?? '' }}</td></tr>@endforeach
</table>
@endif
<h2>@t('Production')</h2>
<table class="g"><tr><th>@tb('Date')</th><th>@tb('Employé')</th><th class="r">@tb('Produit bon')</th><th class="r">@tb('Rebut')</th><th class="r">@tb('Heures')</th><th class="r">@tb('Coût total')</th><th>@tb('Observations')</th></tr>
  @foreach ($w['logs'] as $l)<tr><td>{{ $day($l['log_date']) }}</td><td>{{ $l['employee_name'] ?? '—' }}</td><td class="r">{{ $q($l['good_qty']) }}</td><td class="r">{{ $q($l['scrap_qty']) }}</td><td class="r">{{ $q($l['hours']) }}</td><td class="r">{{ $m($l['total_cost']) }}</td><td>{{ $l['note'] }}</td></tr>@endforeach
  @if (count($w['logs']) === 0)@for ($i = 0; $i < 4; $i++)<tr>@for ($j = 0; $j < 7; $j++)<td style="height:16px"></td>@endfor</tr>@endfor @else
  <tr class="tot"><td colspan="2">@t('Total')</td><td class="r">{{ $q($w['produced_qty']) }}</td><td class="r">{{ $q($w['scrap_qty']) }}</td><td></td><td class="r">{{ $m($w['costs']['total']) }}</td><td>@t('Coût unitaire') : {{ $m($w['costs']['unit']) }}</td></tr>@endif
</table>
<table class="box" style="margin-top:18px"><tr><td>@t('Responsable de production (nom et signature)')</td><td>@t('Contrôle qualité (nom et signature)')</td></tr></table>
</body></html>
