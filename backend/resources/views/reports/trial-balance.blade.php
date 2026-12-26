@php
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '—';
  $types = ['asset' => 'Actif', 'liability' => 'Passif', 'equity' => 'Capitaux propres', 'income' => 'Produits', 'expense' => 'Charges'];
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { size: A4; margin: 2cm; }
    body { font-family: Helvetica, Arial, sans-serif; color: #1e293b; font-size: 11px; }
    h1 { font-size: 20px; margin-bottom: 2px; }
    .sub { color: #64748b; margin-bottom: 20px; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { text-align: left; background: #f1f5f9; padding: 6px 8px; border-bottom: 2px solid #cbd5e1; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; }
    td { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    .r { text-align: right; }
    .brand { color: #10b981; }
    .totals td { border-top: 2px solid #cbd5e1; font-weight: bold; }
  </style>
</head>
<body>
  <h1>@tb('Balance générale')</h1>
  <p class="sub">
    @if($date_from || $date_to) @t('Du {a} au {b}', $day($date_from), $day($date_to)) · @endif
    @t('Édité le {a}', now('Africa/Tunis')->format('d/m/Y H:i'))
  </p>

  <table>
    <thead>
      <tr><th>@tb('Code')</th><th>@tb('Compte')</th><th>@tb('Type')</th><th class="r">@tb('Débit')</th><th class="r">@tb('Crédit')</th><th class="r">@tb('Solde')</th></tr>
    </thead>
    <tbody>
      @foreach($rows as $r)
      <tr>
        <td>{{ $r['code'] }}</td>
        <td>@t(\App\Support\PrintLang::account($r['name']))</td>
        <td>@t($types[$r['type']] ?? $r['type'])</td>
        <td class="r">{{ number_format($r['debit'], 3, ',', ' ') }}</td>
        <td class="r">{{ number_format($r['credit'], 3, ',', ' ') }}</td>
        <td class="r">{{ number_format($r['balance'], 3, ',', ' ') }}</td>
      </tr>
      @endforeach
      <tr class="totals">
        <td colspan="3">@t('Total')</td>
        <td class="r">{{ number_format($total_debit, 3, ',', ' ') }}</td>
        <td class="r">{{ number_format($total_credit, 3, ',', ' ') }}</td>
        <td class="r">@if (abs($total_debit - $total_credit) < 0.0005) @t('Équilibrée') @else @t('DÉSÉQUILIBRÉE') @endif</td>
      </tr>
    </tbody>
  </table>
</body>
</html>
