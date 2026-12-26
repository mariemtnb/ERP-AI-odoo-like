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
  {{ $c['company']['address'] }}<br>@t('MF') : {{ $c['company']['tax_id'] ?: '—' }}</div>
@foreach ($banner as $line)<div class="banner">@tb($line)</div>@endforeach
<div class="sep"></div>
<table>
  <tr><td>@t('Ticket n°')</td><td class="r b">{{ $ticket->number() }}</td></tr>
  <tr><td>@t('Date')</td><td class="r">{{ \Carbon\Carbon::parse($c['issued_at'])->format('d/m/Y H:i:s') }}</td></tr>
  <tr><td>@t('Type')</td><td class="r">@t($ops[$c['operation']]) — @t($kinds[$c['kind']])</td></tr>
  @if ($c['original'])<tr><td class="label">@t($c['kind'] === 'copy' ? 'Copie du ticket' : 'Ticket remboursé')</td><td class="r">{{ $c['original'] }}</td></tr>@endif
  @if (! empty($c['original_issued_at']))<tr><td>@t('Date de l\'original')</td><td class="r">{{ \Carbon\Carbon::parse($c['original_issued_at'])->format('d/m/Y H:i:s') }}</td></tr>@endif
  @if ($c['register'])<tr><td>@t('Caisse')</td><td class="r">{{ $c['register'] }}</td></tr>@endif
  @if ($c['fiscal'])<tr><td>@t('IMDF')</td><td class="r">{{ $c['fiscal']['imdf'] }}</td></tr>@endif
  <tr><td>@t('Agent')</td><td class="r">{{ $c['agent'] }}</td></tr>
  @if ($c['customer'])<tr><td>@t('Client')</td><td class="r">{{ $c['customer']['name'] }}{{ $c['customer']['tax_id'] ? ' — '.$c['customer']['tax_id'] : '' }}</td></tr>@endif
  @if ($c['reason'])<tr><td>@t('Motif')</td><td class="r">{{ $c['reason'] }}</td></tr>@endif
</table>
<div class="sep"></div>
<table class="items">
  <tr class="b"><td>@tb('Article')</td><td class="r">@tb('Qté × PU HT')</td><td class="r">@tb('Taux TVA')</td><td class="r">@tb('Montant HT')</td></tr>
  @foreach ($c['lines'] as $l)
    <tr><td>{{ $l['name'] }}</td>
      <td class="r">{{ rtrim(rtrim($n($l['quantity']), '0'), ',') }} × {{ $n($l['unit_ht']) }}</td>
      <td class="r">{{ (float) $l['vat_rate'] }} %</td><td class="r">{{ $n($l['ht']) }}</td></tr>
  @endforeach
</table>
<div class="sep"></div>
<table>
  <tr><td>@t('Total HT')</td><td class="r">{{ $n($c['total_ht']) }}</td></tr>
  @if ((float) $c['fodec'])<tr><td>@t('FODEC')</td><td class="r">{{ $n($c['fodec']) }}</td></tr>@endif
  @if ((float) $c['duty'])<tr><td>@t('Droit de consommation')</td><td class="r">{{ $n($c['duty']) }}</td></tr>@endif
  @foreach ($c['taxes'] as $t)<tr><td>@t('TVA {a} % sur {b}', (float) $t['rate'], $n($t['base']))</td><td class="r">{{ $n($t['amount']) }}</td></tr>@endforeach
  <tr class="total"><td>@tb('TOTAL TTC (TND)')</td><td class="r">{{ $n($c['total']) }}</td></tr>
  @if ((float) $c['discounts'])<tr><td>@t('Remises TTC comprises')</td><td class="r">{{ $n($c['discounts']) }}</td></tr>@endif
  @foreach ($c['payments'] as $p)<tr><td>@t($methods[$p['method']] ?? $p['method'])</td><td class="r">{{ $n($p['amount']) }}</td></tr>@endforeach
  @if ($c['payments'] && $c['operation'] !== 'refund')<tr><td>@t('Rendu')</td><td class="r">{{ $n($c['change']) }}</td></tr>@endif
</table>
<div class="sep"></div>
@if ($c['fiscal'])
  <div class="c">@t('Réf. MDF') : {{ $c['fiscal']['reference'] }}<br>@if ($qr)<img src="{{ $qr }}" style="width: 110px; margin-top: 4px">@endif</div>
@elseif ($c['onsite'])
  <div class="c b">@t('TICKET NON FISCAL')<br><span class="small">@t('Caisse non raccordée à NACEF') : @t('pas de code QR')</span></div>
@endif
<div class="c small" style="margin-top: 4px">@t('Empreinte') {{ substr($ticket->hash, 0, 16) }} · {{ $c['software'] }}</div>
