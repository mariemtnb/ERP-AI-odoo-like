@php
  $m = fn ($n) => number_format((float) $n, 3, ',', ' ');
  $cheque = $r->kind === 'cheque';
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('BORDEREAU DE REMISE {a} À L\'ENCAISSEMENT', $cheque ? 'DE CHÈQUES' : "D'EFFETS")</h1>
<div class="sub">@t('N° {a}', $r->number) · {{ $r->remittance_date->format('d/m/Y') }}</div>
<table class="g" style="margin-bottom:10px">
  <tr><th style="width:22%">@tb('Banque')</th><td>{{ $r->bankAccount->bank?->name }}{{ $r->bankAccount->branch ? ' — '.$r->bankAccount->branch : '' }}</td></tr>
  <tr><th>@tb('Titulaire du compte')</th><td>{{ $company->legal_name ?: $company->trade_name }}</td></tr>
  <tr><th>@tb('RIB à créditer')</th><td>{{ $r->bankAccount->rib ?: '—' }}</td></tr>
</table>
<table class="g">
  <tr><th style="width:5%">#</th><th style="width:18%">@tb($cheque ? 'N° du chèque' : "N° de l'effet")</th><th>@tb($cheque ? 'Tireur' : 'Tiré')</th>
    <th style="width:16%">@tb('Banque tirée')</th>@unless($cheque)<th style="width:21%">@tb('RIB du tiré')</th>@endunless
    <th style="width:11%">@tb($cheque ? 'Émis le' : 'Échéance')</th><th class="r" style="width:14%">@tb('Montant (TND)')</th></tr>
  @foreach ($items as $i)
    <tr><td>{{ $loop->iteration }}</td><td>{{ $i->instrument_reference ?: $i->number }}</td><td>{{ $i->counterpartyLabel() }}</td>
      <td>{{ $i->draweeBank?->short_name ?: '—' }}</td>@unless($cheque)<td>{{ $i->drawee_rib ?: '—' }}</td>@endunless
      <td>{{ ($cheque ? $i->issue_date : $i->due_date)?->format('d/m/Y') }}</td><td class="r">{{ $m($i->amount) }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="{{ $cheque ? 5 : 6 }}">@t('Total') — {{ $r->items_count }} @t($cheque ? 'chèque(s)' : 'effet(s)')</td><td class="r">{{ $m($r->total) }}</td></tr>
</table>
<p>@t('Arrêté le présent bordereau à la somme de') : <strong>{{ \App\Support\PrintLang::words((float) $r->total) }}</strong>.</p>
<table class="head" style="margin-top:26px"><tr><td>@t('Signature et cachet du remettant')</td><td class="r">@t('Cachet et date de réception de la banque')</td></tr></table>
</body></html>
