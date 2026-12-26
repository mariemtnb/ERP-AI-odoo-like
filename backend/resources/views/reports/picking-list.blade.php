@php
  $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ',');
  $ar = fn ($t) => (string) $t;
  $stock = \App\Models\WarehouseStock::where('warehouse_id', $warehouse->id)->whereIn('product_id', $lines->pluck('product_id'))->pluck('quantity', 'product_id');
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; } .big td { padding: 7px 5px; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('LISTE DE PRÉPARATION')</h1>
<div class="sub">{{ $s->number }} · @t('Commande') {{ $s->sale?->number ?? '—' }} · {{ $ar($s->customer?->name ?? '') }} · @t('Dépôt') : {{ $ar($warehouse->name) }}</div>
<table class="g big">
  <tr><th style="width:18%">@tb('Référence')</th><th>@tb('Désignation')</th><th class="r" style="width:14%">@tb('En stock')</th><th class="r" style="width:14%">@tb('À préparer')</th><th style="width:14%">@tb('Préparé')</th></tr>
  @foreach ($lines as $l)
    <tr><td>{{ $l->product?->sku }}</td><td>{{ $ar($l->product?->name) }}</td><td class="r">{{ $q($stock[$l->product_id] ?? 0) }}</td><td class="r"><strong>{{ $q($l->quantity) }}</strong></td><td></td></tr>
  @endforeach
</table>
<table class="head" style="margin-top:24px"><tr><td>@t('Préparé par') :</td><td class="r">@t('Contrôlé par') :</td></tr></table>
</body></html>
