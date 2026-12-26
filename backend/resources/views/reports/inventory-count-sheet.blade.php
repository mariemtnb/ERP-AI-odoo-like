@php $q = fn ($n) => $n === null ? '' : rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ','); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8">
<style>.g th.r { text-align: right; } .foot { position: fixed; bottom: -14px; left: 0; right: 0; font-size: 8px; color: #6b7280; }</style>
</head><body>
@include('reports._fs-style')
<div class="foot"><span>{{ $count->number }} — {{ $count->warehouse?->name }}</span></div>
<h1>@tb('FEUILLE DE COMPTAGE') — @tb('INVENTAIRE PHYSIQUE')</h1>
<div class="sub">{{ $count->number }} · @t('Dépôt') : {{ $count->warehouse?->name }} · @t('Date') : {{ $count->count_date->format('d/m/Y') }}@if ($blind) · @t('comptage à l’aveugle') @endif</div>
<table class="g">
  <tr><th style="width:12%">@tb('Réf').</th><th>@tb('Article')</th><th style="width:14%">@tb('Lot / péremption')</th><th style="width:7%">@tb('Unité')</th>
    @unless($blind)<th class="r" style="width:11%">@tb('Qté théorique')</th>@endunless
    <th class="r" style="width:13%">@tb('Qté comptée')</th><th style="width:18%">@tb('Observation')</th></tr>
  @foreach ($lines as $l)
    <tr @if(!$l->stock_lot_id) style="font-weight:bold" @endif>
      <td>{{ $l->stock_lot_id ? '' : $l->product?->sku }}</td>
      <td>{{ $l->stock_lot_id ? '↳' : $l->product?->name }}</td>
      <td>{{ $l->lot?->lot_number }}{{ $l->lot?->expiry_date ? ' · '.$l->lot->expiry_date->format('d/m/Y') : '' }}</td>
      <td>{{ $l->product?->unit }}</td>
      @unless($blind)<td class="r">{{ $q($l->book_qty) }}</td>@endunless
      <td class="r" style="height:16px">{{ $q($l->counted_qty) }}</td><td>{{ $l->note }}</td>
    </tr>
  @endforeach
</table>
<table class="head" style="margin-top:18px"><tr><td>@t('Compté par') : ______________________</td><td>@t('Contrôlé par') : ______________________</td><td class="r">@t('Signature')</td></tr></table>
</body></html>
