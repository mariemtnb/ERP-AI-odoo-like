@php
  $company = \App\Models\CompanyProfile::current();
  $isQuote = ! ($sale->invoice ?? null) && ($sale->status ?? '') !== 'confirmed';
  $byRate = [];
  foreach ($sale->lines as $line) {
      $key = (string) (float) $line->tax_rate;
      $byRate[$key] ??= ['base' => 0.0, 'vat' => 0.0];
      $byRate[$key]['base'] += $line->netAmount();
      $byRate[$key]['vat'] += $line->vatAmount();
  }
  ksort($byRate, SORT_NUMERIC);
  $net = array_sum(array_column($byRate, 'base'));
  $vat = array_sum(array_column($byRate, 'vat'));
  $stamp = (float) ($sale->stamp_duty ?? 0);
  $fodec = (float) $sale->lines->sum(fn ($l) => method_exists($l, 'fodecAmount') ? $l->fodecAmount() : 0);
  $duty = (float) $sale->lines->sum(fn ($l) => method_exists($l, 'dutyAmount') ? $l->dutyAmount() : 0);
  $ht = $net - $fodec - $duty;
  $vatMention = ($sale instanceof \App\Models\Sale) ? \App\Services\SaleVatRegimeService::mention($sale) : null;
  $fmt = fn ($n) => number_format((float) $n, 3, ',', ' ');
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: DejaVu Sans, sans-serif; color: #1e293b; font-size: 11px; }
    h1 { font-size: 24px; color: #4f46e5; margin: 0; }
    .meta { text-align: right; color: #475569; }
    .label { font-size: 9px; text-transform: uppercase; color: #94a3b8; }
    table { width: 100%; border-collapse: collapse; }
    .lines { margin-top: 16px; }
    .lines th { text-align: left; background: #f1f5f9; padding: 7px; border-bottom: 2px solid #cbd5e1; font-size: 9px; text-transform: uppercase; }
    .lines td { padding: 7px; border-bottom: 1px solid #e2e8f0; }
    .r { text-align: right !important; }
    .header td, .parties td { border: none; padding: 0; vertical-align: top; }
    .parties { margin: 20px 0 4px; }
    .totals { width: 55%; margin-top: 14px; }
    .totals td { padding: 4px 7px; }
    .totals .grand td { font-size: 14px; font-weight: bold; border-top: 2px solid #1e293b; padding-top: 8px; }
    .vat { width: 55%; margin-top: 14px; }
    .vat th { background: #f1f5f9; padding: 5px 7px; font-size: 9px; text-transform: uppercase; text-align: left; }
    .vat td { padding: 4px 7px; border-bottom: 1px solid #e2e8f0; }
    .footer { margin-top: 40px; font-size: 9px; color: #94a3b8; text-align: center; }
  </style>
</head>
<body>
  <table class="header">
    <tr>
      <td>
        <h1>@tb($isQuote ? 'DEVIS' : 'FACTURE')</h1>
        <strong>{{ $company->legal_name ?: ($company->trade_name ?: 'Intelligent ERP') }}</strong><br>
        @if ($company->fullTaxId()) @t('Matricule fiscal') : {{ $company->fullTaxId() }}<br> @endif
        @if ($company->trade_register) @t('RC') : {{ $company->trade_register }}<br> @endif
        @if ($company->address) {{ $company->address }} {{ $company->postal_code }} {{ $company->city }}<br> @endif
        @if ($company->phone) @t('Tél') : {{ $company->phone }} @endif
      </td>
      <td class="meta">
        <strong>{{ $invoice->number }}</strong><br>
        @t('Date') : {{ $invoice->issued_at?->format('d/m/Y') }}<br>
        @if (! $isQuote) @t('Commande') : {{ $sale->number }} ({{ $sale->sale_date->format('d/m/Y') }}) @endif
        @if ($isQuote && ($sale->quote_valid_until ?? null)) @t('Valable jusqu\'au') : {{ $sale->quote_valid_until->format('d/m/Y') }} @endif
      </td>
    </tr>
  </table>

  <table class="parties">
    <tr>
      <td>
        <p class="label">@t($isQuote ? 'Client' : 'Facturé à')</p>
        <strong>{{ $sale->customer->name }}</strong><br>
        @if ($sale->customer->tax_id) @t('Matricule fiscal') : {{ $sale->customer->tax_id }}<br> @endif
        @if ($sale->customer->address) {{ $sale->customer->address }}<br> @endif
        @if ($sale->customer->email) {{ $sale->customer->email }}<br> @endif
        @if ($sale->customer->phone) {{ $sale->customer->phone }} @endif
      </td>
    </tr>
  </table>

  <table class="lines">
    <thead>
      <tr><th>@tb('Réf')</th><th>@tb('Désignation')</th><th class="r">@tb('Qté')</th><th class="r">@tb('P.U. TTC')</th><th class="r">@tb('TVA')</th><th class="r">@tb('Total TTC')</th></tr>
    </thead>
    <tbody>
      @foreach ($sale->lines as $line)
      <tr>
        <td>{{ $line->product->sku }}</td>
        <td>{{ $line->product->name }}@if ((float) $line->discount_pct > 0) <br><span class="label">@t('Remise {a} %', (float) $line->discount_pct)</span>@endif</td>
        <td class="r">{{ (float) $line->quantity }}</td>
        <td class="r">{{ $fmt($line->unit_price) }}</td>
        <td class="r">{{ (float) $line->tax_rate }} %</td>
        <td class="r">{{ $fmt($line->subtotal()) }}</td>
      </tr>
      @endforeach
    </tbody>
  </table>

  <table class="totals" align="right">
    <tr><td>@t('Total HT')</td><td class="r">{{ $fmt($ht) }}</td></tr>
    @if ($fodec > 0)
    <tr><td>@t('FODEC')</td><td class="r">{{ $fmt($fodec) }}</td></tr>
    @endif
    @if ($duty > 0)
    <tr><td>@t('Droit de consommation')</td><td class="r">{{ $fmt($duty) }}</td></tr>
    @endif
    <tr><td>@t('Total TVA')</td><td class="r">{{ $fmt($vat) }}</td></tr>
    <tr><td>@t('Total TTC')</td><td class="r">{{ $fmt($net + $vat) }}</td></tr>
    @if ($stamp > 0)
    <tr><td>@t('Timbre fiscal')</td><td class="r">{{ $fmt($stamp) }}</td></tr>
    @endif
    <tr class="grand"><td>@t('Net à payer (TND)')</td><td class="r">{{ $fmt($sale->total_amount) }}</td></tr>
  </table>

  @if ($vatMention)
  <p style="margin-top:10px; font-weight:bold">{{ $vatMention }}</p>
  @endif

  @if (count($byRate) > 0)
  <table class="vat">
    <thead><tr><th>@tb('Taux TVA')</th><th class="r">@tb('Base imposable')</th><th class="r">@tb('Montant TVA')</th></tr></thead>
    <tbody>
      @foreach ($byRate as $rate => $row)
      <tr><td>{{ (float) $rate }} %</td><td class="r">{{ $fmt($row['base']) }}</td><td class="r">{{ $fmt($row['vat']) }}</td></tr>
      @endforeach
    </tbody>
  </table>
  @endif

  @if ($isQuote && $stamp <= 0 && $company->stamp_duty_enabled)
  <p class="label" style="margin-top:12px">@t('Le timbre fiscal éventuel s\'ajoute à la facture').</p>
  @endif

  @if ($response ?? null)
  <table class="lines" style="page-break-inside: avoid"><tr>
    <td style="width:55%">
      <p class="label">@t('Bon pour accord') — @t('accepté et signé en ligne')</p>
      <strong>{{ $response->signer_name }}</strong>@if ($response->signer_role) , {{ $response->signer_role }}@endif<br>
      @t('Le {a} (heure de Tunis)', $response->created_at->timezone('Africa/Tunis')->format('d/m/Y à H:i'))<br>
      <span class="label">@t('Adresse IP') {{ $response->ip ?: '—' }}<br>@t('Empreinte du contenu') {{ $response->content_hash }}</span>
    </td>
    <td style="text-align:center">
      @if ($signature ?? null)<img src="data:image/png;base64,{{ $signature }}" style="width:200px">
      @else<span style="font-size:20px; font-style:italic">{{ $response->signer_name }}</span>@endif
    </td>
  </tr></table>
  @endif

  @php $e = $invoice->einvoice ?? null; @endphp
  @if ($e && $e->status === \App\Models\EInvoice::ACCEPTED)
  <table class="lines"><tr>
    @if ($e->ttn_qr && extension_loaded('gd'))<td style="width:90px"><img src="data:image/png;base64,{{ $e->ttn_qr }}" style="width:80px;height:80px"></td>@endif
    <td>@t('Copie de la facture électronique enregistrée auprès de Tunisie TradeNet (El Fatoora) sous la référence') :<br><strong>{{ $e->ttn_reference }}</strong></td>
  </tr></table>
  @elseif ($invoice instanceof \App\Models\Invoice && \App\Services\EInvoice\EInvoiceService::required($invoice))
  <p class="label" style="margin-top:14px">@t('Facture électronique') : @t('en attente de validation par El Fatoora (TTN)')</p>
  @endif

  <p class="footer">@t('Généré par Intelligent ERP') — {{ $invoice->number }}</p>
</body>
</html>
