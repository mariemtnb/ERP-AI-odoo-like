@php
  $n = fn ($v) => number_format((float) $v, 3, ',', ' ');
  $ops = ['sale' => 'Vente', 'refund' => 'Remboursement', 'training' => 'Formation'];
  $kinds = ['normal' => 'NORMAL', 'copy' => 'COPIE', 'proforma' => 'PRO-FORMA'];
  $methods = ['cash' => 'Espèces', 'card' => 'Carte bancaire', 'cheque' => 'Chèque'];
  $banner = array_filter([
    $c['kind'] === 'copy' ? 'TICKET COPIE' : null,
    $c['kind'] === 'proforma' ? 'TICKET PRO-FORMA' : null,
    $c['operation'] === 'refund' ? 'TICKET REMBOURSEMENT' : null,
    $c['operation'] === 'training' ? 'TICKET FORMATION' : null,
  ]);
@endphp
<style>
  @page { margin: 10px 12px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #000; }
  table { width: 100%; border-collapse: collapse; } td, th { padding: 1.5px 0; vertical-align: top; text-align: left; }
  .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; }
  .banner { border: 1.5px solid #000; padding: 4px; text-align: center; font-weight: bold; font-size: 11px; margin: 5px 0; }
  .sep { border-top: 1px dashed #000; margin: 5px 0; } .total td { font-size: 12px; font-weight: bold; border-top: 1.5px solid #000; border-bottom: 1.5px solid #000; padding: 3px 0; }
  .items .r, .label { white-space: nowrap; padding-left: 5px; } .label { padding-left: 0; }
  .small { font-size: 7px; }
</style>
<div class="c"><span class="b" style="font-size: 11px">{{ $c['company']['trade_name'] ?: $c['company']['legal_name'] }}</span><br>
  @if ($c['company']['trade_name'] && $c['company']['legal_name'] !== $c['company']['trade_name']){{ $c['company']['legal_name'] }}<br>@endif
  {{ $c['company']['address'] }}<br>MF : {{ $c['company']['tax_id'] ?: '—' }}</div>
@foreach ($banner as $line)<div class="banner">{{ $line }}</div>@endforeach
<div class="sep"></div>
<table>
  <tr><td>Ticket n°</td><td class="r b">{{ $ticket->number() }}</td></tr>
  <tr><td>Date</td><td class="r">{{ \Carbon\Carbon::parse($c['issued_at'])->format('d/m/Y H:i:s') }}</td></tr>
  <tr><td>Type</td><td class="r">{{ $ops[$c['operation']] }} — {{ $kinds[$c['kind']] }}</td></tr>
  @if ($c['original'])<tr><td class="label">{{ $c['kind'] === 'copy' ? 'Copie du ticket' : 'Ticket remboursé' }}</td><td class="r">{{ $c['original'] }}</td></tr>@endif
  @if (! empty($c['original_issued_at']))<tr><td>Date de l'original</td><td class="r">{{ \Carbon\Carbon::parse($c['original_issued_at'])->format('d/m/Y H:i:s') }}</td></tr>@endif
  @if ($c['register'])<tr><td>Caisse</td><td class="r">{{ $c['register'] }}</td></tr>@endif
  @if ($c['fiscal'])<tr><td>IMDF</td><td class="r">{{ $c['fiscal']['imdf'] }}</td></tr>@endif
  <tr><td>Agent</td><td class="r">{{ $c['agent'] }}</td></tr>
  @if ($c['customer'])<tr><td>Client</td><td class="r">{{ $c['customer']['name'] }}{{ $c['customer']['tax_id'] ? ' — '.$c['customer']['tax_id'] : '' }}</td></tr>@endif
  @if ($c['reason'])<tr><td>Motif</td><td class="r">{{ $c['reason'] }}</td></tr>@endif
</table>
<div class="sep"></div>
<table class="items">
  <tr class="b"><td>Article</td><td class="r">Qté × PU HT</td><td class="r">TVA</td><td class="r">Total HT</td></tr>
  @foreach ($c['lines'] as $l)
    <tr><td>{{ $l['name'] }}</td>
      <td class="r">{{ rtrim(rtrim($n($l['quantity']), '0'), ',') }} × {{ $n($l['unit_ht']) }}</td>
      <td class="r">{{ (float) $l['vat_rate'] }} %</td><td class="r">{{ $n($l['ht']) }}</td></tr>
  @endforeach
</table>
<div class="sep"></div>
<table>
  <tr><td>Total HT</td><td class="r">{{ $n($c['total_ht']) }}</td></tr>
  @if ((float) $c['fodec'])<tr><td>FODEC</td><td class="r">{{ $n($c['fodec']) }}</td></tr>@endif
  @if ((float) $c['duty'])<tr><td>Droit de consommation</td><td class="r">{{ $n($c['duty']) }}</td></tr>@endif
  @foreach ($c['taxes'] as $t)<tr><td>TVA {{ (float) $t['rate'] }} % sur {{ $n($t['base']) }}</td><td class="r">{{ $n($t['amount']) }}</td></tr>@endforeach
  <tr class="total"><td>TOTAL TTC (TND)</td><td class="r">{{ $n($c['total']) }}</td></tr>
  @if ((float) $c['discounts'])<tr><td>Remises TTC comprises</td><td class="r">{{ $n($c['discounts']) }}</td></tr>@endif
  @foreach ($c['payments'] as $p)<tr><td>{{ $methods[$p['method']] ?? $p['method'] }}</td><td class="r">{{ $n($p['amount']) }}</td></tr>@endforeach
  @if ($c['payments'] && $c['operation'] !== 'refund')<tr><td>Rendu</td><td class="r">{{ $n($c['change']) }}</td></tr>@endif
</table>
<div class="sep"></div>
@if ($c['fiscal'])
  <div class="c">Réf. MDF : {{ $c['fiscal']['reference'] }}<br>@if ($qr)<img src="{{ $qr }}" style="width: 110px; margin-top: 4px">@endif</div>
@elseif ($c['onsite'])
  <div class="c b">TICKET NON FISCAL<br><span class="small">Caisse non raccordée à NACEF : pas de code QR</span></div>
@endif
<div class="c small" style="margin-top: 4px">Empreinte {{ substr($ticket->hash, 0, 16) }} · {{ $c['software'] }}</div>
