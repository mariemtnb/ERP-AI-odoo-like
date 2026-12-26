<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 11px; }
    .top { width: 100%; border-collapse: collapse; }
    .top td { border: none; padding: 0; vertical-align: top; }
    .rep { font-size: 10px; line-height: 1.4; }
    h1 { font-size: 15px; text-align: center; margin: 18px 0 4px; text-transform: uppercase; }
    .sub { text-align: center; font-size: 10px; color: #4b5563; margin-bottom: 14px; }
    .box { border: 1px solid #111827; margin-top: 10px; }
    .box-title { background: #e5e7eb; padding: 5px 8px; font-weight: bold; border-bottom: 1px solid #111827; }
    .box-body { padding: 8px; }
    .kv { width: 100%; border-collapse: collapse; }
    .kv td { padding: 3px 4px; border: none; }
    .kv td.k { width: 34%; color: #374151; }
    .amounts { width: 100%; border-collapse: collapse; }
    .amounts th, .amounts td { border: 1px solid #111827; padding: 6px; }
    .amounts th { background: #f3f4f6; font-size: 10px; }
    .r { text-align: right; }
    .total td { font-weight: bold; }
    .decl { margin-top: 16px; font-size: 10px; line-height: 1.5; }
    .sign { width: 100%; margin-top: 18px; border-collapse: collapse; }
    .sign td { border: none; vertical-align: top; }
    .stamp { border: 1px dashed #6b7280; height: 70px; width: 220px; text-align: center; color: #6b7280; font-size: 9px; padding-top: 4px; }
    .foot { margin-top: 18px; font-size: 9px; color: #6b7280; text-align: center; }
  </style>
</head>
<body>
  <table class="top">
    <tr>
      <td class="rep">
        @t('RÉPUBLIQUE TUNISIENNE')<br>
        @t('MINISTÈRE DES FINANCES')<br>
        @t('Direction Générale des Impôts')
      </td>
      <td class="rep" style="text-align:right">
        @t('Certificat N°') <strong>{{ $payment->certificate_number }}</strong><br>
        @if($payment->tej_number)@t('Élaboré sur TEJ') — @t('N°') <strong>{{ $payment->tej_number }}</strong><br>@endif
        @t('Date de paiement') : {{ $payment->payment_date?->format('d/m/Y') }}<br>
        @t('Paiement') : {{ $payment->number }}
      </td>
    </tr>
  </table>

  <h1>@tb('Certificat de retenue d\'impôt')<br>@t('sur le revenu ou d\'impôt sur les sociétés')</h1>
  <div class="sub">@t('Retenue à la source') — @t('Code de l\'IRPP et de l\'IS')</div>

  <div class="box">
    <div class="box-title">A — @t('Personne ou organisme payeur')</div>
    <div class="box-body">
      <table class="kv">
        <tr><td class="k">@t('Matricule fiscal')</td><td><strong>{{ $company->fullTaxId() ?: '—' }}</strong></td></tr>
        <tr><td class="k">@t('Dénomination')</td><td>{{ $company->legal_name ?: $company->trade_name }}</td></tr>
        <tr><td class="k">@t('Adresse')</td><td>{{ trim(($company->address ?? '').' '.($company->postal_code ?? '').' '.($company->city ?? '')) ?: '—' }}</td></tr>
      </table>
    </div>
  </div>

  <div class="box">
    <div class="box-title">B — @t('Retenues effectuées')</div>
    <div class="box-body">
      <table class="amounts">
        <thead>
          <tr>
            <th style="text-align:left">@tb('Nature du revenu / de l\'opération')</th>
            <th class="r">@tb('Taux')</th>
            <th class="r">@tb('Montant brut (TND)')</th>
            <th class="r">@tb('Retenue (TND)')</th>
            <th class="r">@tb('Montant net servi (TND)')</th>
          </tr>
        </thead>
        <tbody>
          <tr>
            <td>@t($rateLabel)</td>
            <td class="r">{{ rtrim(rtrim(number_format((float) $payment->withholding_rate, 2, ',', ' '), '0'), ',') }} %</td>
            <td class="r">{{ number_format($gross, 3, ',', ' ') }}</td>
            <td class="r">{{ number_format((float) $payment->withholding_amount, 3, ',', ' ') }}</td>
            <td class="r">{{ number_format((float) $payment->amount, 3, ',', ' ') }}</td>
          </tr>
          <tr class="total">
            <td colspan="2">@t('Total')</td>
            <td class="r">{{ number_format($gross, 3, ',', ' ') }}</td>
            <td class="r">{{ number_format((float) $payment->withholding_amount, 3, ',', ' ') }}</td>
            <td class="r">{{ number_format((float) $payment->amount, 3, ',', ' ') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="box">
    <div class="box-title">C — @t('Bénéficiaire')</div>
    <div class="box-body">
      <table class="kv">
        <tr><td class="k">@t('Matricule fiscal / CIN')</td><td><strong>{{ $payment->supplier?->tax_id ?: '—' }}</strong></td></tr>
        <tr><td class="k">@t('Nom, prénom ou raison sociale')</td><td>{{ $payment->supplier?->name ?? '—' }}</td></tr>
        <tr><td class="k">@t('Adresse')</td><td>{{ $payment->supplier?->address ?: '—' }}</td></tr>
      </table>
    </div>
  </div>

  <p class="decl">
    @t('Je soussigné, certifie exacts les renseignements figurant sur le présent certificat et m\'expose aux sanctions prévues par la loi pour toute inexactitude').
  </p>

  <table class="sign">
    <tr>
      <td>@t('Fait à {a}, le {b}', $company->city ?: '................', $payment->payment_date?->format('d/m/Y'))</td>
      <td style="text-align:right"><div class="stamp">@t('Signature et cachet du payeur')<br><br><br><br></div></td>
    </tr>
  </table>

  <p class="foot">@t('Généré par Intelligent ERP') — {{ $payment->certificate_number }}</p>
</body>
</html>
