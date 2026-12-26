@php $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '—'; @endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { size: A4; margin: 2cm; }
    body { font-family: Helvetica, Arial, sans-serif; color: #1e293b; font-size: 11px; }
    h1 { font-size: 20px; margin-bottom: 2px; }
    h2 { font-size: 13px; margin: 22px 0 6px; }
    .sub { color: #64748b; margin-bottom: 20px; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; background: #f1f5f9; padding: 6px 8px; border-bottom: 2px solid #cbd5e1; font-size: 10px; text-transform: uppercase; letter-spacing: .05em; }
    td { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    .r { text-align: right; }
    .brand { color: #10b981; }
    .subtotal td { border-top: 2px solid #cbd5e1; font-weight: bold; }
    .net { margin-top: 26px; font-size: 15px; font-weight: bold; text-align: right; }
    .profit { color: #047857; }
    .loss { color: #b91c1c; }
  </style>
</head>
<body>
  <h1>@tb('Compte de résultat')</h1>
  <p class="sub">
    @if($date_from || $date_to) @t('Du {a} au {b}', $day($date_from), $day($date_to)) · @endif
    @t('Édité le {a}', now('Africa/Tunis')->format('d/m/Y H:i'))
  </p>

  <h2>@tb('Produits')</h2>
  <table>
    <thead><tr><th>@tb('Code')</th><th>@tb('Compte')</th><th class="r">@tb('Montant')</th></tr></thead>
    <tbody>
      @forelse($income as $r)
        <tr><td>{{ $r['code'] }}</td><td>@t(\App\Support\PrintLang::account($r['name']))</td><td class="r">{{ number_format($r['balance'], 3, ',', ' ') }}</td></tr>
      @empty
        <tr><td colspan="3">@t('Aucun produit sur cette période').</td></tr>
      @endforelse
      <tr class="subtotal"><td colspan="2">@t('Total des produits')</td><td class="r">{{ number_format($total_income, 3, ',', ' ') }}</td></tr>
    </tbody>
  </table>

  <h2>@tb('Charges')</h2>
  <table>
    <thead><tr><th>@tb('Code')</th><th>@tb('Compte')</th><th class="r">@tb('Montant')</th></tr></thead>
    <tbody>
      @forelse($expenses as $r)
        <tr><td>{{ $r['code'] }}</td><td>@t(\App\Support\PrintLang::account($r['name']))</td><td class="r">{{ number_format($r['balance'], 3, ',', ' ') }}</td></tr>
      @empty
        <tr><td colspan="3">@t('Aucune charge sur cette période').</td></tr>
      @endforelse
      <tr class="subtotal"><td colspan="2">@t('Total des charges')</td><td class="r">{{ number_format($total_expenses, 3, ',', ' ') }}</td></tr>
    </tbody>
  </table>

  <p class="net">
    @if ($net_profit >= 0) @t('Bénéfice net') @else @t('Perte nette') @endif :
    <span class="{{ $net_profit >= 0 ? 'profit' : 'loss' }}">{{ number_format(abs($net_profit), 3, ',', ' ') }}</span>
  </p>
</body>
</html>
