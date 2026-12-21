@php
  $f = fn ($n) => number_format((float) $n, 3, ',', ' ');
  $pct = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ',').' %';
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { margin: 28px 32px; }
    body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 10px; }
    h1 { font-size: 15px; text-align: center; margin: 6px 0 2px; }
    .sub { text-align: center; color: #4b5563; font-size: 9px; margin-bottom: 10px; }
    h2 { font-size: 11px; background: #e5e7eb; padding: 4px 6px; margin: 12px 0 4px; border: 1px solid #111827; }
    table { width: 100%; border-collapse: collapse; }
    .grid td, .grid th { border: 1px solid #6b7280; padding: 4px 6px; }
    .grid th { background: #f3f4f6; text-align: left; font-size: 9px; }
    .r { text-align: right; }
    .tot td { font-weight: bold; background: #f9fafb; }
    .plain td { border: none; padding: 2px 4px; }
    .note { font-size: 8.5px; color: #4b5563; margin-top: 6px; }
  </style>
</head>
<body>
  <table class="plain">
    <tr>
      <td>RÉPUBLIQUE TUNISIENNE<br>MINISTÈRE DES FINANCES<br>Direction Générale des Impôts</td>
      <td class="r">Exercice : <strong>{{ $r->fiscal_year }}</strong> (du {{ $d['from'] }} au {{ $d['to'] }})<br>
        Échéance : {{ $r->due_date?->format('d/m/Y') }}</td>
    </tr>
  </table>
  <h1>IMPÔT SUR LES SOCIÉTÉS — DÉTERMINATION ET LIQUIDATION</h1>
  <div class="sub">Établi à partir de la comptabilité — montants en dinars tunisiens</div>

  <table class="plain">
    <tr><td style="width:30%">Raison sociale :</td><td><strong>{{ $company->legal_name ?: $company->trade_name }}</strong></td></tr>
    <tr><td>Matricule fiscal :</td><td>{{ $company->fullTaxId() }}</td></tr>
    <tr><td>Adresse :</td><td>{{ $company->address }} {{ $company->postal_code }} {{ $company->city }}</td></tr>
  </table>

  <h2>1 — Détermination du résultat fiscal</h2>
  <table class="grid">
    <tr><td>Produits de l'exercice</td><td class="r" style="width:24%">{{ $f($d['total_income']) }}</td></tr>
    <tr><td>Charges de l'exercice</td><td class="r">{{ $f($d['total_expenses']) }}</td></tr>
    <tr class="tot"><td>Résultat comptable</td><td class="r">{{ $f($d['accounting_result']) }}</td></tr>
    <tr><td colspan="2"><strong>Réintégrations</strong></td></tr>
    @forelse ($d['add_backs'] as $a)
      <tr><td>&nbsp;&nbsp;{{ $a['label'] }}</td><td class="r">{{ $f($a['amount']) }}</td></tr>
    @empty
      <tr><td colspan="2">&nbsp;&nbsp;Néant</td></tr>
    @endforelse
    <tr><td colspan="2"><strong>Déductions</strong></td></tr>
    @forelse ($d['deductions'] as $a)
      <tr><td>&nbsp;&nbsp;{{ $a['label'] }}</td><td class="r">({{ $f($a['amount']) }})</td></tr>
    @empty
      <tr><td colspan="2">&nbsp;&nbsp;Néant</td></tr>
    @endforelse
    <tr class="tot"><td>Résultat fiscal</td><td class="r">{{ $f($d['fiscal_result']) }}</td></tr>
    <tr class="tot"><td>Bénéfice imposable (arrondi au dinar inférieur)</td><td class="r">{{ $f($d['taxable_result']) }}</td></tr>
  </table>

  <h2>2 — Calcul de l'impôt</h2>
  <table class="grid">
    <tr><td>Impôt sur les sociétés au taux de {{ $pct($d['rate']) }}</td><td class="r" style="width:24%">{{ $f($d['corporate_tax']) }}</td></tr>
    <tr><td>Minimum d'impôt (chiffre d'affaires local TTC {{ $f($d['turnover_ttc']) }})</td><td class="r">{{ $f($d['minimum_tax']) }}</td></tr>
    <tr class="tot"><td>Impôt dû {{ $d['minimum_applies'] ? '(minimum d\'impôt)' : '' }}</td><td class="r">{{ $f($d['tax_due']) }}</td></tr>
  </table>

  <h2>3 — Liquidation</h2>
  <table class="grid">
    <tr><td>Impôt dû</td><td class="r" style="width:24%">{{ $f($d['tax_due']) }}</td></tr>
    @foreach ($d['installments'] as $i)
      <tr><td>&nbsp;&nbsp;Moins : acompte provisionnel n° {{ $i['number'] }} payé le {{ $i['paid_at'] }}</td><td class="r">({{ $f($i['amount']) }})</td></tr>
    @endforeach
    <tr><td>&nbsp;&nbsp;Moins : retenues à la source supportées</td><td class="r">({{ $f($d['withholdings']) }})</td></tr>
    <tr class="tot"><td>{{ $d['balance'] >= 0 ? 'Reste à payer au titre de l\'IS' : 'Excédent d\'impôt (à reporter ou à restituer)' }}</td><td class="r">{{ $f(abs($d['balance'])) }}</td></tr>
    <tr><td>Contribution sociale de solidarité (CSS)</td><td class="r">{{ $f($d['css']) }}</td></tr>
    <tr class="tot"><td>Total à payer</td><td class="r">{{ $f($d['to_pay']) }}</td></tr>
  </table>

  @if ($r->paid_at)
    <p class="note">Payé le {{ $r->paid_at->format('d/m/Y') }}{{ $r->receipt_number ? ' — quittance n° '.$r->receipt_number : '' }}.</p>
  @endif
  <p class="note">
    Pré-rempli par Intelligent ERP le {{ now()->format('d/m/Y') }} ({{ $r->status }}). Les réintégrations et déductions fiscales
    autres que l'IS et les pénalités sont saisies par l'utilisateur. À reporter sur la déclaration annuelle officielle.
  </p>
</body>
</html>
