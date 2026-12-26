@php
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '—';
  $titles = ['Sales report' => 'Rapport des ventes', 'Purchases report' => 'Rapport des achats', 'Stock report' => 'État du stock'];
  $statuses = ['draft' => 'Brouillon', 'confirmed' => 'Confirmé', 'partial' => 'Partiel', 'received' => 'Reçu', 'cancelled' => 'Annulé'];
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: DejaVu Sans, sans-serif; color: #1e293b; font-size: 11px; }
    h1 { font-size: 20px; margin-bottom: 2px; }
    .sub { color: #64748b; margin-bottom: 20px; }
    table { width: 100%; border-collapse: collapse; margin-top: 10px; }
    th { text-align: left; background: #f1f5f9; padding: 6px 8px; border-bottom: 2px solid #cbd5e1; font-size: 10px; text-transform: uppercase; }
    td { padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    .r { text-align: right; }
    .low { color: #dc2626; font-weight: bold; }
    .cancelled { color: #94a3b8; text-decoration: line-through; }
    .totals { margin-top: 16px; text-align: right; font-size: 13px; }
    .brand { color: #4f46e5; }
  </style>
</head>
<body>
  <h1>@tb($titles[$title] ?? $title)</h1>
  <p class="sub">
    @isset($date_from) @t('Du {a} au {b}', $day($date_from), $day($date_to)) · @endisset
    @t('Édité le {a}', now('Africa/Tunis')->format('d/m/Y H:i'))
  </p>

  @if (!empty($rows) && isset($rows[0]['sku']))
  <table>
    <thead>
      <tr><th>@tb('Référence')</th><th>@tb('Produit')</th><th>@tb('Catégorie')</th><th class="r">@tb('Quantité')</th><th class="r">@tb('Minimum')</th><th class="r">@tb('Valeur du stock')</th></tr>
    </thead>
    <tbody>
      @foreach ($rows as $r)
      <tr>
        <td>{{ $r['sku'] }}</td>
        <td @if($r['low']) class="low" @endif>{{ $r['name'] }}</td>
        <td>{{ $r['category'] }}</td>
        <td class="r @if($r['low']) low @endif">{{ rtrim(rtrim(number_format((float) $r['quantity'], 3, ',', ' '), '0'), ',') }}</td>
        <td class="r">{{ rtrim(rtrim(number_format((float) $r['min_level'], 3, ',', ' '), '0'), ',') }}</td>
        <td class="r">{{ number_format($r['value'], 3, ',', ' ') }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>
  <p class="totals">{{ $count }} @t('produits') · @t('Valeur totale du stock') : <strong>{{ number_format($total, 3, ',', ' ') }}</strong></p>
  @else
  <table>
    <thead>
      <tr><th>@tb('Numéro')</th><th>@tb('Date')</th><th>@tb('Tiers')</th><th>@tb('État')</th><th class="r">@tb('Total')</th></tr>
    </thead>
    <tbody>
      @foreach ($rows as $r)
      <tr @if($r['status'] === 'cancelled') class="cancelled" @endif>
        <td>{{ $r['number'] }}</td>
        <td>{{ $day($r['date']) }}</td>
        <td>{{ $r['customer'] }}</td>
        <td>@t($statuses[$r['status']] ?? $r['status'])</td>
        <td class="r">{{ number_format($r['total'], 3, ',', ' ') }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>
  <p class="totals">{{ $count }} @t('documents') · @t('Total') : <strong>{{ number_format($total, 3, ',', ' ') }}</strong></p>
  @endif
</body>
</html>
