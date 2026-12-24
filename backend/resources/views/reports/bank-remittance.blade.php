@php
  $m = fn ($n) => number_format((float) $n, 3, ',', ' ');
  $cheque = $r->kind === 'cheque';
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>BORDEREAU DE REMISE {{ $cheque ? 'DE CHÈQUES' : "D'EFFETS" }} À L'ENCAISSEMENT</h1>
<div class="sub">N° {{ $r->number }} · {{ $r->remittance_date->format('d/m/Y') }}</div>
<table class="g" style="margin-bottom:10px">
  <tr><th style="width:22%">Banque</th><td>{{ $r->bankAccount->bank?->name }}{{ $r->bankAccount->branch ? ' — '.$r->bankAccount->branch : '' }}</td></tr>
  <tr><th>Titulaire du compte</th><td>{{ $company->legal_name ?: $company->trade_name }}</td></tr>
  <tr><th>RIB à créditer</th><td>{{ $r->bankAccount->rib ?: '—' }}</td></tr>
</table>
<table class="g">
  <tr><th style="width:5%">#</th><th style="width:18%">N° {{ $cheque ? 'du chèque' : "de l'effet" }}</th><th>{{ $cheque ? 'Tireur' : 'Tiré' }}</th>
    <th style="width:16%">Banque tirée</th>@unless($cheque)<th style="width:21%">RIB du tiré</th>@endunless
    <th style="width:11%">{{ $cheque ? 'Émis le' : 'Échéance' }}</th><th class="r" style="width:14%">Montant (TND)</th></tr>
  @foreach ($items as $i)
    <tr><td>{{ $loop->iteration }}</td><td>{{ $i->instrument_reference ?: $i->number }}</td><td>{{ \App\Support\ArabicShaper::visual($i->counterpartyLabel()) }}</td>
      <td>{{ $i->draweeBank?->short_name ?: '—' }}</td>@unless($cheque)<td>{{ $i->drawee_rib ?: '—' }}</td>@endunless
      <td>{{ ($cheque ? $i->issue_date : $i->due_date)?->format('d/m/Y') }}</td><td class="r">{{ $m($i->amount) }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="{{ $cheque ? 5 : 6 }}">Total — {{ $r->items_count }} {{ $cheque ? 'chèque(s)' : 'effet(s)' }}</td><td class="r">{{ $m($r->total) }}</td></tr>
</table>
<p>Arrêté le présent bordereau à la somme de : <strong>{{ \App\Support\FrenchAmount::dinars((float) $r->total) }}</strong>.</p>
<table class="head" style="margin-top:26px"><tr><td>Signature et cachet du remettant</td><td class="r">Cachet et date de réception de la banque</td></tr></table>
</body></html>
