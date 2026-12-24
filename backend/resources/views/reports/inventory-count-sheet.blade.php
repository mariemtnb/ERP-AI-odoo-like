@php $q = fn ($n) => $n === null ? '' : rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ','); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8">
<style>.g th.r { text-align: right; } .foot { position: fixed; bottom: -14px; left: 0; right: 0; font-size: 8px; color: #6b7280; }</style>
</head><body>
@include('reports._fs-style')
<div class="foot"><span>{{ $count->number }} — {{ $count->warehouse?->name }}</span></div>
<h1>FEUILLE DE COMPTAGE — INVENTAIRE PHYSIQUE</h1>
<div class="sub">{{ $count->number }} · Dépôt : {{ $count->warehouse?->name }} · Date : {{ $count->count_date->format('d/m/Y') }}{{ $blind ? ' · comptage à l’aveugle' : '' }}</div>
<table class="g">
  <tr><th style="width:12%">Réf.</th><th>Article</th><th style="width:14%">Lot / péremption</th><th style="width:7%">Unité</th>
    @unless($blind)<th class="r" style="width:11%">Qté théorique</th>@endunless
    <th class="r" style="width:13%">Qté comptée</th><th style="width:18%">Observation</th></tr>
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
<table class="head" style="margin-top:18px"><tr><td>Compté par : ______________________</td><td>Contrôlé par : ______________________</td><td class="r">Signature</td></tr></table>
</body></html>
