@php
  $f = fn ($n) => number_format((float) $n, 3, ',', ' ');
  $pct = fn ($n) => $n === null ? '' : rtrim(rtrim(number_format((float) $n, 3, ',', ' '), '0'), ',').' %';
  $months = ['01' => 'Janvier', '02' => 'Février', '03' => 'Mars', '04' => 'Avril', '05' => 'Mai', '06' => 'Juin',
             '07' => 'Juillet', '08' => 'Août', '09' => 'Septembre', '10' => 'Octobre', '11' => 'Novembre', '12' => 'Décembre'];
  [$year, $month] = explode('-', $d->period);
  $sum = collect($data['summary'] ?? [])->keyBy('key');
  $vat = $data['vat'] ?? [];
  $box = fn ($v) => '<span class="cb">'.($v ? 'X' : '&nbsp;').'</span>';
  $c = $data['company'] ?? [];
@endphp
<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8">
  <style>
    @page { margin: 26px 30px; }
    body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 9.5px; }
    h1 { font-size: 16px; text-align: center; margin: 4px 0 2px; }
    .sub { text-align: center; color: #4b5563; font-size: 9px; margin-bottom: 8px; }
    h2 { font-size: 11px; background: #e5e7eb; padding: 4px 6px; margin: 12px 0 4px; border: 1px solid #111827; }
    table { width: 100%; border-collapse: collapse; }
    .grid th, .grid td { border: 1px solid #6b7280; padding: 3px 5px; }
    .grid th { background: #f3f4f6; font-size: 8.5px; text-align: left; }
    .r { text-align: right; }
    .c { text-align: center; }
    .tot td { font-weight: bold; background: #f9fafb; }
    .plain td { border: none; padding: 2px 4px; }
    .cb { display: inline-block; width: 10px; height: 10px; border: 1px solid #111827; text-align: center; font-size: 8px; line-height: 10px; }
    .muted { color: #6b7280; }
    .note { font-size: 8px; color: #4b5563; margin-top: 4px; }
    .page-break { page-break-before: always; }
    .sign { border: 1px solid #111827; padding: 8px; }
  </style>
</head>
<body>
  <table class="plain">
    <tr>
      <td>RÉPUBLIQUE TUNISIENNE<br>MINISTÈRE DES FINANCES<br>Direction Générale des Impôts</td>
      <td class="r">Code déclaration : <strong>{{ $d->kind }}</strong> ({{ $d->kind === '2' ? 'rectificative' : 'spontanée' }})<br>
        Mois : <strong>{{ $month }}</strong> ({{ $months[$month] ?? '' }}) — Année : <strong>{{ $year }}</strong><br>
        Échéance : {{ $d->due_date?->format('d/m/Y') }}</td>
    </tr>
  </table>
  <h1>DÉCLARATION MENSUELLE DES IMPÔTS</h1>
  <div class="sub">Établie d'après l'imprimé de la DGI (édition 2023) — montants en dinars tunisiens</div>

  <table class="grid">
    <tr><th>Matricule fiscal</th><th>Code TVA</th><th>Code catégorie</th><th>N° établissement secondaire</th></tr>
    <tr><td>{{ $c['tax_id'] ?? '' }}</td><td>{{ $c['vat_code'] ?? '' }}</td><td>{{ $c['category_code'] ?? '' }}</td><td>{{ $c['establishment_code'] ?? '' }}</td></tr>
  </table>
  <table class="plain" style="margin-top:4px">
    <tr><td style="width:28%">Nom et prénom ou raison sociale :</td><td><strong>{{ $c['name'] ?? '' }}</strong></td></tr>
    <tr><td>Adresse du siège :</td><td>{{ $c['address'] ?? '' }} {{ $c['postal_code'] ?? '' }}</td></tr>
    <tr><td>Activité :</td><td>{{ $c['activity'] ?? '' }}</td></tr>
  </table>

  <h2>Nature des impôts et taxes payés par la présente déclaration</h2>
  <table class="plain">
    <tr>
      <td>{!! $box(($sum['withholding']['amount'] ?? 0) > 0) !!} Retenue à la source</td>
      <td>{!! $box(($sum['tfp']['amount'] ?? 0) > 0) !!} TFP</td>
      <td>{!! $box(($sum['foprolos']['amount'] ?? 0) > 0) !!} FOPROLOS</td>
      <td>{!! $box(($sum['consumption']['amount'] ?? 0) > 0) !!} Droit de consommation</td>
    </tr>
    <tr>
      <td>{!! $box(($sum['vat']['amount'] ?? 0) > 0 || ($vat['collected'] ?? 0) > 0) !!} TVA</td>
      <td>{!! $box(($sum['other_turnover']['amount'] ?? 0) > 0) !!} Autres taxes sur le CA</td>
      <td>{!! $box(($sum['stamp']['amount'] ?? 0) > 0) !!} Droit de timbre</td>
      <td>{!! $box(($sum['tcl']['amount'] ?? 0) > 0) !!} Collectivités locales (TCL)</td>
    </tr>
  </table>

  <h2>Retenue à la source</h2>
  <table class="grid">
    <tr><th style="width:7%">Ligne</th><th>Libellé</th><th class="r" style="width:16%">Assiette (D)</th><th class="r" style="width:9%">Taux</th><th class="r" style="width:16%">Montant retenu (D)</th></tr>
    @forelse ($data['withholding']['lines'] ?? [] as $l)
      <tr><td class="c">{{ $l['line'] }}</td><td>{{ $l['label'] }}</td><td class="r">{{ $f($l['base']) }}</td><td class="r">{{ $pct($l['rate']) }}</td><td class="r">{{ $f($l['amount']) }}</td></tr>
    @empty
      <tr><td colspan="5" class="muted">Néant</td></tr>
    @endforelse
    <tr class="tot"><td colspan="4">Total</td><td class="r">{{ $f($data['withholding']['total'] ?? 0) }}</td></tr>
  </table>

  <h2>Taxe de formation professionnelle (TFP) et FOPROLOS</h2>
  <table class="grid">
    <tr><th>Libellé</th><th class="r">Assiette — salaires bruts (D)</th><th class="r">Taux</th><th class="r">Montant dû (D)</th></tr>
    <tr><td>Taxe de formation professionnelle</td><td class="r">{{ $f($data['tfp']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['tfp']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['tfp']['amount'] ?? 0) }}</td></tr>
    <tr><td>Contribution au FOPROLOS</td><td class="r">{{ $f($data['foprolos']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['foprolos']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['foprolos']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>Taxe sur la valeur ajoutée</h2>
  <table class="grid">
    <tr><th>Libellé</th><th class="r">Montant HT (D)</th><th class="r">Taux</th><th class="r">TVA due (I)</th><th class="r">TVA déductible (II)</th></tr>
    <tr><td colspan="5"><strong>1 — Chiffre d'affaires soumis à la TVA (hors TVA)</strong></td></tr>
    @forelse ($vat['turnover_by_rate'] ?? [] as $row)
      <tr><td>&nbsp;&nbsp;Taux {{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['base']) }}</td><td class="r">{{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['vat']) }}</td><td></td></tr>
    @empty
      <tr><td colspan="5" class="muted">&nbsp;&nbsp;Néant</td></tr>
    @endforelse
    @if (($vat['suspension']['base'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;Chiffre d'affaires réalisé en suspension de TVA (art. 11) — TVA suspendue {{ $f($vat['suspension']['suspended_vat'] ?? 0) }}</td><td class="r">{{ $f($vat['suspension']['base']) }}</td><td></td><td></td><td></td></tr>
    @endif
    @if (($vat['exempt']['base'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;Chiffre d'affaires exonéré</td><td class="r">{{ $f($vat['exempt']['base']) }}</td><td></td><td></td><td></td></tr>
    @endif
    <tr><td colspan="5"><strong>2 — Achats soumis à la TVA ouvrant droit à déduction (hors TVA) — autres achats locaux</strong></td></tr>
    @forelse ($vat['purchases_by_rate'] ?? [] as $row)
      <tr><td>&nbsp;&nbsp;Taux {{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['base']) }}</td><td class="r">{{ $pct($row['rate']) }}</td><td></td><td class="r">{{ $f($row['vat']) }}</td></tr>
    @empty
      <tr><td colspan="5" class="muted">&nbsp;&nbsp;Néant</td></tr>
    @endforelse
    @if (($vat['imports']['vat'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;Importations — TVA payée en douane</td><td class="r">{{ $f($vat['imports']['base']) }}</td><td></td><td></td><td class="r">{{ $f($vat['imports']['vat']) }}</td></tr>
    @endif
    @if (($vat['financing']['vat'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;Leasing et commissions bancaires</td><td class="r">{{ $f($vat['financing']['base']) }}</td><td></td><td></td><td class="r">{{ $f($vat['financing']['vat']) }}</td></tr>
    @endif
    <tr><td colspan="5"><strong>4 — Régularisations</strong></td></tr>
    <tr><td>&nbsp;&nbsp;Déduction complémentaire — opérations de résiliation et d'annulation (avoirs)</td><td></td><td></td><td></td><td class="r">{{ $f($vat['credit_notes_vat'] ?? 0) }}</td></tr>
    @if (($vat['vat_withheld'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;TVA retenue à la source par les organismes publics</td><td></td><td></td><td></td><td class="r">{{ $f($vat['vat_withheld']) }}</td></tr>
    @endif
    @if (($vat['vat_adjustments'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp;Régularisation — TVA sur créances irrécouvrables</td><td></td><td></td><td></td><td class="r">{{ $f($vat['vat_adjustments']) }}</td></tr>
    @endif
    <tr class="tot"><td colspan="3">Total</td><td class="r">{{ $f($vat['collected'] ?? 0) }}</td><td class="r">{{ $f($vat['deductible'] ?? 0) }}</td></tr>
  </table>
  <table class="grid" style="margin-top:4px">
    <tr><td>Reste : (I) − (II)</td><td class="r" style="width:22%">{{ $f(($vat['collected'] ?? 0) - ($vat['deductible'] ?? 0)) }}</td></tr>
    <tr><td>Crédit de TVA du mois précédent</td><td class="r">{{ $f($vat['credit_carried'] ?? 0) }}</td></tr>
    <tr class="tot"><td>{{ ($vat['credit_out'] ?? 0) > 0 ? 'Crédit à reporter (C)' : 'TVA à payer (P)' }}</td><td class="r">{{ $f(($vat['credit_out'] ?? 0) > 0 ? $vat['credit_out'] : ($vat['due'] ?? 0)) }}</td></tr>
  </table>
  @if (($vat['pending_bills_vat'] ?? 0) > 0 || ($vat['unbilled_receipts_vat'] ?? 0) > 0)
    <p class="note">Non déduit ce mois : TVA sur factures fournisseurs en anomalie {{ $f($vat['pending_bills_vat'] ?? 0) }} D ; TVA sur réceptions sans facture {{ $f($vat['unbilled_receipts_vat'] ?? 0) }} D.</p>
  @endif

  <div class="page-break"></div>

  <h2>Autres taxes sur le chiffre d'affaires</h2>
  <table class="grid">
    <tr><th>Taxe</th><th class="r">Assiette HT (D)</th><th class="r">Taux</th><th class="r">Montant dû (D)</th></tr>
    <tr><td>Redevance professionnelle — FODEC</td><td class="r">{{ $f($data['other_turnover']['fodec']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['other_turnover']['fodec']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['other_turnover']['fodec']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>Droit de consommation</h2>
  <table class="grid">
    <tr><td>Droit de consommation facturé (articles soumis) — base {{ $f($data['consumption']['base'] ?? 0) }}</td><td class="r" style="width:22%">{{ $f($data['consumption']['invoiced'] ?? 0) }}</td></tr>
    @if (($data['consumption']['manual'] ?? 0) > 0)
    <tr><td>Droit de consommation saisi manuellement</td><td class="r">{{ $f($data['consumption']['manual']) }}</td></tr>
    @endif
    <tr class="tot"><td>Droit de consommation dû</td><td class="r">{{ $f($data['consumption']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>Droit de timbre</h2>
  <table class="grid">
    <tr><th>3 — Droit dû sur les autres documents : code document</th><th class="r">Nombre de documents</th><th class="r">Droit dû (D)</th></tr>
    <tr><td>Factures</td><td class="r">{{ $data['stamp']['documents'] ?? 0 }}</td><td class="r">{{ $f($data['stamp']['amount'] ?? 0) }}</td></tr>
    <tr class="tot"><td colspan="2">Total général (IV)</td><td class="r">{{ $f($data['stamp']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>Taxe sur les établissements à caractère industriel, commercial ou professionnel (TCL)</h2>
  <table class="grid">
    <tr><th>Libellé</th><th class="r">Assiette (D)</th><th class="r">Taux</th><th class="r">Montant dû (D)</th></tr>
    <tr><td>Chiffre d'affaires brut local réalisé</td><td class="r">{{ $f($data['tcl']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['tcl']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['tcl']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>Récapitulatif des impôts et taxes à payer</h2>
  <table class="grid">
    <tr><th>Impôt ou taxe</th><th class="r">Montant en principal (I)</th><th class="r">Déduction (II)</th><th class="r">Montant dû (III)=(I)−(II)</th><th class="r">Pénalités de retard</th><th class="r">Total</th></tr>
    @foreach ($data['summary'] ?? [] as $s)
      <tr><td>{{ $s['label'] }}</td><td class="r">{{ $f($s['amount']) }}</td><td class="r">—</td><td class="r">{{ $f($s['amount']) }}</td><td class="r"></td><td class="r">{{ $f($s['amount']) }}</td></tr>
    @endforeach
    <tr class="tot"><td>Total</td><td class="r">{{ $f($data['principal'] ?? 0) }}</td><td class="r">—</td><td class="r">{{ $f($data['principal'] ?? 0) }}</td><td class="r">{{ $f($data['penalties'] ?? 0) }}</td><td class="r">{{ $f($data['total'] ?? 0) }}</td></tr>
  </table>

  <table class="plain" style="margin-top:12px">
    <tr>
      <td style="width:55%; vertical-align:top" class="sign">
        Recette des finances de : <strong>{{ $d->recette_name ?: '..............................' }}</strong>
        &nbsp; Code recette : <strong>{{ $d->recette_code ?: '......' }}</strong><br><br>
        Code paiement : {!! $box($d->paid_at) !!} 1 — paiement total<br><br>
        N° de la quittance : <strong>{{ $d->receipt_number ?: '..............................' }}</strong><br>
        Date de la quittance : <strong>{{ $d->paid_at?->format('d/m/Y') ?: '...... / ...... / ............' }}</strong><br><br>
        <span class="muted">Cachet de la recette</span>
      </td>
      <td style="width:45%; vertical-align:top" class="sign">
        Je soussigné, certifie l'exactitude des renseignements contenus dans la présente déclaration.<br><br>
        Fait à ........................, le ...... / ...... / ............<br><br><br>
        <span class="muted">Signature</span>
      </td>
    </tr>
  </table>

  <p class="note">
    Pré-remplie par Intelligent ERP le {{ now()->format('d/m/Y') }} à partir de la comptabilité ({{ $d->status }}).
    Les montants sont à reporter sur l'imprimé officiel ou sur la télédéclaration. Les lignes absentes sont néant.
  </p>
</body>
</html>
