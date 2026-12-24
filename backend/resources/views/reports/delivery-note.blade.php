@php
  $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ',');
  $ar = fn ($t) => \App\Support\ArabicShaper::visual((string) $t);
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; } .box td { border: 1px solid #9ca3af; height: 70px; vertical-align: top; padding: 5px; width: 50%; }</style></head><body>
@include('reports._fs-style')
<h1>BON DE LIVRAISON</h1>
<div class="sub">N° {{ $s->number }} · {{ ($s->shipped_at ?? $s->created_at)?->timezone('Africa/Tunis')->format('d/m/Y') }}
  @if ($s->status === 'cancelled') · <strong>ANNULÉ</strong>@elseif ($s->status === 'pending') · <strong>non encore expédié</strong>@endif</div>
<table class="g" style="margin-bottom:10px">
  <tr><th style="width:22%">Expéditeur</th><td>{{ $ar($company->legal_name ?: $company->trade_name) }}{{ $company->address ? ' — '.$ar($company->address.' '.$company->city) : '' }}</td></tr>
  <tr><th>Client</th><td>{{ $ar($s->customer?->name ?? '—') }}{{ $s->customer?->tax_id ? ' — MF : '.$s->customer->tax_id : '' }}</td></tr>
  <tr><th>Adresse de livraison</th><td>{{ $ar($s->address ?: ($s->customer?->address ?: '—')) }}</td></tr>
  <tr><th>Commande</th><td>{{ $s->sale?->number ?? '—' }}{{ $s->backorderOf ? ' — reliquat du bon '.$s->backorderOf->number : '' }}</td></tr>
  @if ($s->tasks->sum('packages'))<tr><th>Colis</th><td>{{ $s->tasks->sum('packages') }}{{ (float) $s->tasks->sum('weight') > 0 ? ' — '.$q($s->tasks->sum('weight')).' kg' : '' }}</td></tr>@endif
  <tr><th>Transporteur</th><td>{{ $ar($s->carrier) }}{{ $s->tracking_number ? ' — suivi '.$s->tracking_number : '' }}</td></tr>
</table>
<table class="g">
  <tr><th style="width:5%">#</th><th style="width:20%">Référence</th><th>Désignation</th><th class="r" style="width:16%">Quantité</th></tr>
  @foreach ($lines as $l)
    <tr><td>{{ $loop->iteration }}</td><td>{{ $l->product?->sku }}</td><td>{{ $ar($l->product?->name) }}</td><td class="r">{{ $q($l->quantity) }}</td></tr>
  @endforeach
</table>
@php $rest = $s->lines->isNotEmpty() ? $s->sale->lines->filter(fn ($l) => $l->remainingToDeliver() > 0) : collect(); @endphp
@if ($s->status !== 'pending' && $rest->isNotEmpty())
  <p style="margin-bottom:2px"><strong>Reste à livrer sur la commande {{ $s->sale->number }} au {{ now()->timezone('Africa/Tunis')->format('d/m/Y') }} :</strong></p>
  @foreach ($rest as $l)<div>{{ $l->product?->sku }} — {{ $ar($l->product?->name) }} : {{ $q($l->remainingToDeliver()) }}</div>@endforeach
@endif
<table class="box" style="margin-top:22px"><tr><td>Remis par (nom et signature)</td><td>Reçu par (nom, date et signature)<br><span class="muted">Réserves éventuelles :</span></td></tr></table>
</body></html>
