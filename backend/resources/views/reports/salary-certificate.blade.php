@php $f = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 11px; }
    h1 { font-size: 15px; text-align: center; margin: 18px 0 4px; text-transform: uppercase; }
    .sub { text-align: center; font-size: 10px; color: #4b5563; margin-bottom: 12px; }
    .box { border: 1px solid #111827; margin-top: 10px; }
    .box-title { background: #e5e7eb; padding: 5px 8px; font-weight: bold; border-bottom: 1px solid #111827; }
    table { width: 100%; border-collapse: collapse; }
    .kv td { padding: 3px 8px; }
    .kv td.k { width: 40%; color: #374151; }
    .amounts td, .amounts th { border: 1px solid #6b7280; padding: 5px 8px; }
    .amounts th { background: #f3f4f6; text-align: left; font-size: 10px; }
    .r { text-align: right; }
    .decl { margin-top: 14px; font-size: 10px; }
    .stamp { border: 1px dashed #6b7280; height: 60px; width: 220px; text-align: center; color: #6b7280; font-size: 9px; padding-top: 4px; float: right; }
  </style>
</head>
<body>
  <table><tr>
    <td>RÉPUBLIQUE TUNISIENNE<br>MINISTÈRE DES FINANCES<br>Direction Générale des Impôts</td>
    <td class="r">Exercice : <strong>{{ $year }}</strong></td>
  </tr></table>
  <h1>Certificat de retenue d'impôt sur le revenu<br>Traitements, salaires, pensions et rentes viagères</h1>
  <div class="sub">Retenue à la source — Code de l'IRPP et de l'IS</div>

  <div class="box"><div class="box-title">A — Employeur</div>
    <table class="kv">
      <tr><td class="k">Matricule fiscal</td><td><strong>{{ $company->fullTaxId() }}</strong></td></tr>
      <tr><td class="k">Raison sociale</td><td>{{ $company->legal_name ?: $company->trade_name }}</td></tr>
      <tr><td class="k">Adresse</td><td>{{ $company->address }} {{ $company->postal_code }} {{ $company->city }}</td></tr>
      <tr><td class="k">N° employeur CNSS</td><td>{{ $company->cnss_employer_number ?: '—' }}</td></tr>
    </table></div>

  <div class="box"><div class="box-title">B — Bénéficiaire</div>
    <table class="kv">
      <tr><td class="k">Nom et prénom</td><td><strong>{{ $row['name'] }}</strong></td></tr>
      <tr><td class="k">{{ $row['id_type'] === '3' ? 'Carte de séjour' : 'CIN' }}</td><td>{{ $row['cin'] ?: '—' }}</td></tr>
      <tr><td class="k">N° assuré social CNSS</td><td>{{ $employee->cnss_number ?: '—' }}</td></tr>
      <tr><td class="k">Emploi</td><td>{{ $row['job'] ?: '—' }}</td></tr>
      <tr><td class="k">Situation familiale / enfants à charge</td><td>{{ ['', 'Célibataire', 'Marié(e)', 'Divorcé(e)', 'Veuf(ve)'][$row['marital_status']] ?? '' }} / {{ $row['children'] }}</td></tr>
      <tr><td class="k">Période</td><td>du {{ \Carbon\Carbon::parse($row['start'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($row['end'])->format('d/m/Y') }}</td></tr>
    </table></div>

  <div class="box"><div class="box-title">C — Montants (TND)</div>
    <table class="amounts">
      <tr><th>Salaire brut</th><td class="r">{{ $f($row['gross']) }}</td></tr>
      <tr><th>Revenu imposable (brut − cotisations CNSS)</th><td class="r">{{ $f($row['taxable']) }}</td></tr>
      <tr><th>Retenue opérée (IRPP)</th><td class="r">{{ $f($row['irpp']) }}</td></tr>
      <tr><th>Contribution sociale de solidarité</th><td class="r">{{ $f($row['css']) }}</td></tr>
      <tr><th>Montant net servi</th><td class="r"><strong>{{ $f($row['net']) }}</strong></td></tr>
    </table></div>

  <p class="decl">Je soussigné, certifie exacts les renseignements figurant sur le présent certificat et m'expose aux sanctions prévues par la loi pour toute inexactitude.</p>
  <p>Fait à {{ $company->city ?: '................' }}, le {{ now()->format('d/m/Y') }}</p>
  <div class="stamp">Signature et cachet de l'employeur</div>
</body>
</html>
