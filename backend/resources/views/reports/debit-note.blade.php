@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
  body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 11px; } table { width: 100%; border-collapse: collapse; }
  h1 { font-size: 20px; color: #4f46e5; margin: 0; } .r { text-align: right; }
  .items td, .items th { border: 1px solid #9ca3af; padding: 5px 6px; } .items th { background: #f3f4f6; text-align: left; font-size: 10px; }
</style></head><body>
<table><tr>
  <td><h1>@tb('NOTE DE DÉBIT')</h1><strong>{{ $company->legal_name ?: $company->trade_name }}</strong><br>@t('MF') : {{ $company->fullTaxId() }}<br>{{ $company->address }} {{ $company->city }}</td>
  <td class="r"><strong>{{ $n->number }}</strong><br>@t('Date') : {{ $n->created_at?->format('d/m/Y') }}<br>@t('Échéancier') : {{ $n->plan?->number }}</td>
</tr></table>
<p style="margin-top:18px"><strong>{{ $n->customer?->name }}</strong>@if ($n->customer?->tax_id)<br>@t('MF') : {{ $n->customer->tax_id }}@endif</p>
<p>@t('Intérêts de retard au taux annuel de {a} % sur les échéances impayées', rtrim(rtrim(number_format((float) $n->rate, 2, ',', ''), '0'), ',')) :</p>
<table class="items">
  <tr><th>@tb('Échéance')</th><th>@tb('Due le')</th><th class="r">@tb('Reste dû')</th><th>@tb('Période')</th><th class="r">@tb('Jours')</th><th class="r">@tb('Intérêts')</th></tr>
  @foreach ($n->details as $l)
    <tr><td>n° {{ $l['sequence'] }}</td><td>{{ \Carbon\Carbon::parse($l['due_date'])->format('d/m/Y') }}</td><td class="r">{{ $f($l['open']) }}</td>
      <td>{{ \Carbon\Carbon::parse($l['from'])->format('d/m/Y') }} → {{ \Carbon\Carbon::parse($l['to'])->format('d/m/Y') }}</td><td class="r">{{ $l['days'] }}</td><td class="r">{{ $f($l['interest']) }}</td></tr>
  @endforeach
  <tr><td colspan="5"><strong>@t('Total à payer (TND)')</strong></td><td class="r"><strong>{{ $f($n->amount) }}</strong></td></tr>
</table>
<p style="font-size:9px;color:#6b7280;margin-top:14px">@t('Intérêts calculés') : @t('reste dû') × @t('taux annuel') × @t('jours / 365. Ajoutés à l\'échéancier comme nouvelle échéance').</p>
</body></html>
