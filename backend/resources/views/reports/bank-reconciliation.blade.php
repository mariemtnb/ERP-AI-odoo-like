@php
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '—';
  $kinds = ['cheque' => 'Chèque', 'traite' => 'Traite', 'billet_a_ordre' => 'Billet à ordre', 'commercial_paper' => 'Effet'];
  $statuses = ['remitted' => 'Remis en banque', 'deposited' => 'Remis en banque', 'in_collection' => 'En cours d\'encaissement', 'pending' => 'En attente', 'unmatched' => 'Non rapprochée', 'partially_matched' => 'Rapprochée en partie', 'matched' => 'Rapprochée', 'disputed' => 'Contestée'];
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { size: A4; margin: 2cm; }
    body { font-family: Helvetica, Arial, sans-serif; color: #1e293b; font-size: 11px; }
    h1 { font-size: 20px; margin-bottom: 2px; }
    h2 { font-size: 13px; margin: 22px 0 6px; }
    .sub { color: #64748b; margin-bottom: 18px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; }
    th { text-align: left; background: #f1f5f9; padding: 6px 8px; border-bottom: 2px solid #cbd5e1; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; }
    td { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    .r { text-align: right; }
    .brand { color: #10b981; }
    .totals td { border-top: 2px solid #cbd5e1; font-weight: bold; }
    .muted { color: #64748b; }
    .warn { color: #b45309; font-weight: bold; }
  </style>
</head>
<body>
  <h1>@tb('État de rapprochement bancaire')</h1>
  <p class="sub">
    {{ $bank_account['label'] }} · {{ $bank_account['bank_name'] }} · {{ $bank_account['currency'] }}
    @if($date_from || $date_to) <br>@t('Du {a} au {b}', $day($date_from), $day($date_to)) @endif
    <br>@t('Édité le {a}', now('Africa/Tunis')->format('d/m/Y H:i'))
  </p>

  <h2>@tb('Soldes')</h2>
  <table>
    <tbody>
      <tr><td>@t('Solde initial')</td><td class="r">{{ number_format((float) $opening_balance, 3, ',', ' ') }}</td></tr>
      <tr><td>@t('Mouvements du relevé')</td><td class="r">{{ number_format((float) $statement_movement, 3, ',', ' ') }}</td></tr>
      <tr><td>@t('Solde du relevé')</td><td class="r">{{ number_format((float) $statement_balance, 3, ',', ' ') }}</td></tr>
      <tr><td>@t('Solde comptable')</td><td class="r">{{ number_format((float) $book_balance, 3, ',', ' ') }}</td></tr>
      <tr class="totals">
        <td>@t('Écart')</td>
        <td class="r {{ (float) $difference == 0.0 ? '' : 'warn' }}">{{ number_format((float) $difference, 3, ',', ' ') }}</td>
      </tr>
    </tbody>
  </table>

  <h2>@tb('Lignes du relevé')</h2>
  <table>
    <tbody>
      <tr><td>@t('Nombre de lignes')</td><td class="r">{{ $counts['total'] }}</td><td>@t('Rapprochées')</td><td class="r">{{ $counts['matched'] }} ({{ number_format((float) $amounts['matched'], 3, ',', ' ') }})</td></tr>
      <tr><td>@t('Rapprochées en partie')</td><td class="r">{{ $counts['partially_matched'] }} ({{ number_format((float) $amounts['partially_matched'], 3, ',', ' ') }})</td><td>@t('Non rapprochées')</td><td class="r">{{ $counts['unmatched'] }} ({{ number_format((float) $amounts['unmatched'], 3, ',', ' ') }})</td></tr>
      <tr><td>@t('Contestées')</td><td class="r">{{ $counts['disputed'] }} ({{ number_format((float) $amounts['disputed'], 3, ',', ' ') }})</td><td></td><td></td></tr>
    </tbody>
  </table>

  @if($instruments_in_transit['count'] > 0)
  <h2>@tb('Effets et chèques en cours d\'encaissement') ({{ $instruments_in_transit['count'] }} · {{ number_format((float) $instruments_in_transit['amount'], 3, ',', ' ') }})</h2>
  <p class="muted">@t('Chèques et effets remis à la banque, pas encore crédités').</p>
  <table>
    <thead><tr><th>@tb('Numéro')</th><th>@tb('Type')</th><th>@tb('Échéance')</th><th>@tb('État')</th><th class="r">@tb('Montant')</th></tr></thead>
    <tbody>
      @foreach($instruments_in_transit['items'] as $i)
      <tr>
        <td>{{ $i['number'] }}</td>
        <td>@t($kinds[$i['kind']] ?? $i['kind'])</td>
        <td>{{ $day($i['due_date']) }}</td>
        <td>@t($statuses[$i['status']] ?? str_replace('_', ' ', $i['status']))</td>
        <td class="r">{{ number_format((float) $i['amount'], 3, ',', ' ') }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>
  @endif

  @if(count($open_items) > 0)
  <h2>@tb('Lignes en attente')</h2>
  <table>
    <thead><tr><th>@tb('Date')</th><th>@tb('Libellé')</th><th>@tb('Référence')</th><th>@tb('État')</th><th class="r">@tb('Montant')</th><th class="r">@tb('Reste')</th></tr></thead>
    <tbody>
      @foreach($open_items as $t)
      <tr>
        <td>{{ $day($t['operation_date']) }}</td>
        <td>{{ \Illuminate\Support\Str::limit($t['label'], 45) }}</td>
        <td>{{ $t['reference'] }}</td>
        <td>@t($statuses[$t['status']] ?? str_replace('_', ' ', $t['status']))</td>
        <td class="r">{{ number_format((float) $t['amount'], 3, ',', ' ') }}</td>
        <td class="r">{{ number_format((float) $t['remaining_amount'], 3, ',', ' ') }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>
  @else
  <h2>@tb('Lignes en attente')</h2>
  <p class="muted">@t('Toutes les lignes du relevé de cette période sont rapprochées').</p>
  @endif
</body>
</html>
