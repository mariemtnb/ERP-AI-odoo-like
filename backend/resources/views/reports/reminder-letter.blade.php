@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); $c = $r->customer; @endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
  body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 11px; line-height: 1.5; }
  .head td { vertical-align: top; } table { width: 100%; border-collapse: collapse; }
  h1 { font-size: 15px; margin: 26px 0 10px; } .r { text-align: right; }
  .items td, .items th { border: 1px solid #9ca3af; padding: 4px 6px; } .items th { background: #f3f4f6; text-align: left; font-size: 10px; }
  .text { white-space: pre-line; margin-top: 14px; }
</style></head><body>
<table class="head"><tr>
  <td><strong>{{ $company->legal_name ?: $company->trade_name }}</strong><br>{{ $company->address }}<br>{{ $company->postal_code }} {{ $company->city }}<br>MF : {{ $company->fullTaxId() }}</td>
  <td class="r">{{ $company->city ?: '' }}, le {{ now()->format('d/m/Y') }}<br><br><strong>{{ $c->name }}</strong><br>{{ $c->address }}</td>
</tr></table>
<h1>{{ ['', 'Rappel de paiement', 'Deuxième rappel de paiement', 'Mise en demeure de payer'][(int) $r->level] ?? 'Relance' }}</h1>
<table class="items">
  <tr><th>Document</th><th>Date</th><th>Échéance</th><th class="r">Montant</th><th class="r">Reste dû</th><th class="r">Retard (j)</th></tr>
  @foreach ($r->items as $i)
    <tr><td>{{ $i['number'] }}</td><td>{{ \Carbon\Carbon::parse($i['date'])->format('d/m/Y') }}</td><td>{{ \Carbon\Carbon::parse($i['due_date'])->format('d/m/Y') }}</td>
      <td class="r">{{ $f($i['amount']) }}</td><td class="r">{{ $f($i['open']) }}</td><td class="r">{{ $i['days_overdue'] }}</td></tr>
  @endforeach
  <tr><td colspan="4"><strong>Total dû</strong></td><td class="r"><strong>{{ $f($r->amount_overdue) }}</strong></td><td></td></tr>
</table>
<div class="text">{{ $text }}</div>
</body></html>
