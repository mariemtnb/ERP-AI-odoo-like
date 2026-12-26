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
      <td>@t('RÉPUBLIQUE TUNISIENNE')<br>@t('MINISTÈRE DES FINANCES')<br>@t('Direction Générale des Impôts')</td>
      <td class="r">@t('Code déclaration') : <strong>{{ $d->kind }}</strong> (@t($d->kind === '2' ? 'rectificative' : 'spontanée'))<br>
        @t('Mois') : <strong>{{ $month }}</strong> (@t($months[$month] ?? '')) — @t('Année') : <strong>{{ $year }}</strong><br>
        @t('Échéance') : {{ $d->due_date?->format('d/m/Y') }}</td>
    </tr>
  </table>
  <h1>@tb('DÉCLARATION MENSUELLE DES IMPÔTS')</h1>
  <div class="sub">@t('Résumé des montants (l\'imprimé officiel de la DGI, en arabe, se télécharge à part)') — @t('montants en dinars tunisiens')</div>

  <table class="grid">
    <tr><th>@tb('Matricule fiscal')</th><th>@tb('Code TVA')</th><th>@tb('Code catégorie')</th><th>@tb('N° établissement secondaire')</th></tr>
    <tr><td>{{ $c['tax_id'] ?? '' }}</td><td>{{ $c['vat_code'] ?? '' }}</td><td>{{ $c['category_code'] ?? '' }}</td><td>{{ $c['establishment_code'] ?? '' }}</td></tr>
  </table>
  <table class="plain" style="margin-top:4px">
    <tr><td style="width:28%">@t('Nom et prénom ou raison sociale') :</td><td><strong>{{ $c['name'] ?? '' }}</strong></td></tr>
    <tr><td>@t('Adresse du siège') :</td><td>{{ $c['address'] ?? '' }} {{ $c['postal_code'] ?? '' }}</td></tr>
    <tr><td>@t('Activité') :</td><td>{{ $c['activity'] ?? '' }}</td></tr>
  </table>

  <h2>@tb('Nature des impôts et taxes payés par la présente déclaration')</h2>
  <table class="plain">
    <tr>
      <td>{!! $box(($sum['withholding']['amount'] ?? 0) > 0) !!} @t('Retenue à la source')</td>
      <td>{!! $box(($sum['tfp']['amount'] ?? 0) > 0) !!} @t('TFP')</td>
      <td>{!! $box(($sum['foprolos']['amount'] ?? 0) > 0) !!} @t('FOPROLOS')</td>
      <td>{!! $box(($sum['consumption']['amount'] ?? 0) > 0) !!} @t('Droit de consommation')</td>
    </tr>
    <tr>
      <td>{!! $box(($sum['vat']['amount'] ?? 0) > 0 || ($vat['collected'] ?? 0) > 0) !!} @t('TVA')</td>
      <td>{!! $box(($sum['other_turnover']['amount'] ?? 0) > 0) !!} @t('Autres taxes sur le CA')</td>
      <td>{!! $box(($sum['stamp']['amount'] ?? 0) > 0) !!} @t('Droit de timbre')</td>
      <td>{!! $box(($sum['tcl']['amount'] ?? 0) > 0) !!} @t('Collectivités locales (TCL)')</td>
    </tr>
  </table>

  <h2>@tb('Retenue à la source')</h2>
  <table class="grid">
    <tr><th style="width:7%">@tb('Ligne')</th><th>@tb('Libellé')</th><th class="r" style="width:16%">@tb('Assiette (D)')</th><th class="r" style="width:9%">@tb('Taux')</th><th class="r" style="width:16%">@tb('Montant retenu (D)')</th></tr>
    @forelse ($data['withholding']['lines'] ?? [] as $l)
      <tr><td class="c">{{ $l['line'] }}</td><td>@t($l['label'])</td><td class="r">{{ $f($l['base']) }}</td><td class="r">{{ $pct($l['rate']) }}</td><td class="r">{{ $f($l['amount']) }}</td></tr>
    @empty
      <tr><td colspan="5" class="muted">@t('Néant')</td></tr>
    @endforelse
    <tr class="tot"><td colspan="4">@t('Total')</td><td class="r">{{ $f($data['withholding']['total'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Taxe de formation professionnelle (TFP) et FOPROLOS')</h2>
  <table class="grid">
    <tr><th>@tb('Libellé')</th><th class="r">@tb('Assiette') — @tb('salaires bruts (D)')</th><th class="r">@tb('Taux')</th><th class="r">@tb('Montant dû (D)')</th></tr>
    <tr><td>@t('Taxe de formation professionnelle')</td><td class="r">{{ $f($data['tfp']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['tfp']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['tfp']['amount'] ?? 0) }}</td></tr>
    <tr><td>@t('Contribution au FOPROLOS')</td><td class="r">{{ $f($data['foprolos']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['foprolos']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['foprolos']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Taxe sur la valeur ajoutée')</h2>
  <table class="grid">
    <tr><th>@tb('Libellé')</th><th class="r">@tb('Montant HT (D)')</th><th class="r">@tb('Taux')</th><th class="r">@tb('TVA due (I)')</th><th class="r">@tb('TVA déductible (II)')</th></tr>
    <tr><td colspan="5"><strong>1 — @t('Chiffre d\'affaires soumis à la TVA (hors TVA)')</strong></td></tr>
    @forelse ($vat['turnover_by_rate'] ?? [] as $row)
      <tr><td>&nbsp;&nbsp; @t('Taux') {{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['base']) }}</td><td class="r">{{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['vat']) }}</td><td></td></tr>
    @empty
      <tr><td colspan="5" class="muted">&nbsp;&nbsp; @t('Néant')</td></tr>
    @endforelse
    @if (($vat['suspension']['base'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('Chiffre d\'affaires réalisé en suspension de TVA (art. 11)') — @t('TVA suspendue') {{ $f($vat['suspension']['suspended_vat'] ?? 0) }}</td><td class="r">{{ $f($vat['suspension']['base']) }}</td><td></td><td></td><td></td></tr>
    @endif
    @if (($vat['exempt']['base'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('Chiffre d\'affaires exonéré')</td><td class="r">{{ $f($vat['exempt']['base']) }}</td><td></td><td></td><td></td></tr>
    @endif
    <tr><td colspan="5"><strong>2 — @t('Achats soumis à la TVA ouvrant droit à déduction (hors TVA)') — @t('autres achats locaux')</strong></td></tr>
    @forelse ($vat['purchases_by_rate'] ?? [] as $row)
      <tr><td>&nbsp;&nbsp; @t('Taux') {{ $pct($row['rate']) }}</td><td class="r">{{ $f($row['base']) }}</td><td class="r">{{ $pct($row['rate']) }}</td><td></td><td class="r">{{ $f($row['vat']) }}</td></tr>
    @empty
      <tr><td colspan="5" class="muted">&nbsp;&nbsp; @t('Néant')</td></tr>
    @endforelse
    @if (($vat['imports']['vat'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('Importations') — @t('TVA payée en douane')</td><td class="r">{{ $f($vat['imports']['base']) }}</td><td></td><td></td><td class="r">{{ $f($vat['imports']['vat']) }}</td></tr>
    @endif
    @if (($vat['financing']['vat'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('Leasing et commissions bancaires')</td><td class="r">{{ $f($vat['financing']['base']) }}</td><td></td><td></td><td class="r">{{ $f($vat['financing']['vat']) }}</td></tr>
    @endif
    <tr><td colspan="5"><strong>4 — @t('Régularisations')</strong></td></tr>
    <tr><td>&nbsp;&nbsp; @t('Déduction complémentaire') — @t('opérations de résiliation et d\'annulation (avoirs)')</td><td></td><td></td><td></td><td class="r">{{ $f($vat['credit_notes_vat'] ?? 0) }}</td></tr>
    @if (($vat['vat_withheld'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('TVA retenue à la source par les organismes publics')</td><td></td><td></td><td></td><td class="r">{{ $f($vat['vat_withheld']) }}</td></tr>
    @endif
    @if (($vat['vat_adjustments'] ?? 0) > 0)
      <tr><td>&nbsp;&nbsp; @t('Régularisation') — @t('TVA sur créances irrécouvrables')</td><td></td><td></td><td></td><td class="r">{{ $f($vat['vat_adjustments']) }}</td></tr>
    @endif
    <tr class="tot"><td colspan="3">@t('Total')</td><td class="r">{{ $f($vat['collected'] ?? 0) }}</td><td class="r">{{ $f($vat['deductible'] ?? 0) }}</td></tr>
  </table>
  <table class="grid" style="margin-top:4px">
    <tr><td>@t('Reste') : (I) − (II)</td><td class="r" style="width:22%">{{ $f(($vat['collected'] ?? 0) - ($vat['deductible'] ?? 0)) }}</td></tr>
    <tr><td>@t('Crédit de TVA du mois précédent')</td><td class="r">{{ $f($vat['credit_carried'] ?? 0) }}</td></tr>
    <tr class="tot"><td>@t(($vat['credit_out'] ?? 0) > 0 ? 'Crédit à reporter (C)' : 'TVA à payer (P)')</td><td class="r">{{ $f(($vat['credit_out'] ?? 0) > 0 ? $vat['credit_out'] : ($vat['due'] ?? 0)) }}</td></tr>
  </table>
  @if (($vat['pending_bills_vat'] ?? 0) > 0 || ($vat['unbilled_receipts_vat'] ?? 0) > 0)
    <p class="note">@t('Non déduit ce mois') : @t('TVA sur factures fournisseurs en anomalie {a} D ; TVA sur réceptions sans facture {b} D', $f($vat['pending_bills_vat'] ?? 0), $f($vat['unbilled_receipts_vat'] ?? 0)).</p>
  @endif

  <div class="page-break"></div>

  <h2>@tb('Autres taxes sur le chiffre d\'affaires')</h2>
  <table class="grid">
    <tr><th>@tb('Taxe')</th><th class="r">@tb('Assiette HT (D)')</th><th class="r">@tb('Taux')</th><th class="r">@tb('Montant dû (D)')</th></tr>
    <tr><td>@t('Redevance professionnelle') — @t('FODEC')</td><td class="r">{{ $f($data['other_turnover']['fodec']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['other_turnover']['fodec']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['other_turnover']['fodec']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Droit de consommation')</h2>
  <table class="grid">
    <tr><td>@t('Droit de consommation facturé (articles soumis)') — @t('base') {{ $f($data['consumption']['base'] ?? 0) }}</td><td class="r" style="width:22%">{{ $f($data['consumption']['invoiced'] ?? 0) }}</td></tr>
    @if (($data['consumption']['manual'] ?? 0) > 0)
    <tr><td>@t('Droit de consommation saisi manuellement')</td><td class="r">{{ $f($data['consumption']['manual']) }}</td></tr>
    @endif
    <tr class="tot"><td>@t('Droit de consommation dû')</td><td class="r">{{ $f($data['consumption']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Droit de timbre')</h2>
  <table class="grid">
    <tr><th>3 — @tb('Droit dû sur les autres documents') : @tb('code document')</th><th class="r">@tb('Nombre de documents')</th><th class="r">@tb('Droit dû (D)')</th></tr>
    <tr><td>@t('Factures')</td><td class="r">{{ $data['stamp']['documents'] ?? 0 }}</td><td class="r">{{ $f($data['stamp']['amount'] ?? 0) }}</td></tr>
    <tr class="tot"><td colspan="2">@t('Total général (IV)')</td><td class="r">{{ $f($data['stamp']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Taxe sur les établissements à caractère industriel, commercial ou professionnel (TCL)')</h2>
  <table class="grid">
    <tr><th>@tb('Libellé')</th><th class="r">@tb('Assiette (D)')</th><th class="r">@tb('Taux')</th><th class="r">@tb('Montant dû (D)')</th></tr>
    <tr><td>@t('Chiffre d\'affaires brut local réalisé')</td><td class="r">{{ $f($data['tcl']['base'] ?? 0) }}</td><td class="r">{{ $pct($data['tcl']['rate'] ?? 0) }}</td><td class="r">{{ $f($data['tcl']['amount'] ?? 0) }}</td></tr>
  </table>

  <h2>@tb('Récapitulatif des impôts et taxes à payer')</h2>
  <table class="grid">
    <tr><th>@tb('Impôt ou taxe')</th><th class="r">@tb('Montant en principal (I)')</th><th class="r">@tb('Déduction (II)')</th><th class="r">@tb('Montant dû (III)=(I)−(II)')</th><th class="r">@tb('Pénalités de retard')</th><th class="r">@tb('Total')</th></tr>
    @foreach ($data['summary'] ?? [] as $s)
      <tr><td>@t($s['label'])</td><td class="r">{{ $f($s['amount']) }}</td><td class="r">—</td><td class="r">{{ $f($s['amount']) }}</td><td class="r"></td><td class="r">{{ $f($s['amount']) }}</td></tr>
    @endforeach
    <tr class="tot"><td>@t('Total')</td><td class="r">{{ $f($data['principal'] ?? 0) }}</td><td class="r">—</td><td class="r">{{ $f($data['principal'] ?? 0) }}</td><td class="r">{{ $f($data['penalties'] ?? 0) }}</td><td class="r">{{ $f($data['total'] ?? 0) }}</td></tr>
  </table>

  <table class="plain" style="margin-top:12px">
    <tr>
      <td style="width:55%; vertical-align:top" class="sign">
        @t('Recette des finances de') : <strong>{{ $d->recette_name ?: '..............................' }}</strong>
        &nbsp; @t('Code recette') : <strong>{{ $d->recette_code ?: '......' }}</strong><br><br>
        @t('Code paiement') : {!! $box($d->paid_at) !!} 1 — @t('paiement total')<br><br>
        @t('N° de la quittance') : <strong>{{ $d->receipt_number ?: '..............................' }}</strong><br>
        @t('Date de la quittance') : <strong>{{ $d->paid_at?->format('d/m/Y') ?: '...... / ...... / ............' }}</strong><br><br>
        <span class="muted">@t('Cachet de la recette')</span>
      </td>
      <td style="width:45%; vertical-align:top" class="sign">
        @t('Je soussigné, certifie l\'exactitude des renseignements contenus dans la présente déclaration').<br><br>
        @t('Fait à ........................, le ...... / ...... /') ............<br><br><br>
        <span class="muted">@t('Signature')</span>
      </td>
    </tr>
  </table>

  <p class="note">
    @t('Pré-remplie par Intelligent ERP le {a} à partir de la comptabilité ({b}). Les montants sont à reporter sur l\'imprimé officiel ou sur la télédéclaration. Les lignes absentes sont néant', now()->format('d/m/Y'), $d->status).
  </p>
</body>
</html>
