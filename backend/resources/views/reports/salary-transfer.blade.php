@php $m = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>ORDRE DE VIREMENT DES SALAIRES</h1>
<div class="sub">{{ $run->number }} · {{ $label }}</div>
<p>À l'attention de {{ $account->bank?->name }}{{ $account->branch ? ' — '.$account->branch : '' }}.</p>
<p>Par le débit de notre compte RIB <strong>{{ $account->rib }}</strong>, veuillez virer le {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }} les montants suivants :</p>
<table class="g">
  <tr><th style="width:5%">#</th><th style="width:14%">Matricule</th><th>Bénéficiaire</th><th style="width:28%">RIB</th><th class="r" style="width:16%">Montant (TND)</th></tr>
  @foreach ($d['lines'] as $l)
    <tr><td>{{ $loop->iteration }}</td><td>{{ $l['code'] }}</td><td>{{ \App\Support\ArabicShaper::visual($l['name']) }}</td><td>{{ $l['rib'] }}</td><td class="r">{{ $m($l['amount']) }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="4">Total — {{ $d['count'] }} virement(s)</td><td class="r">{{ $m($d['total']) }}</td></tr>
</table>
<p>Soit la somme de : <strong>{{ \App\Support\FrenchAmount::dinars($d['total']) }}</strong>.</p>
<table class="head" style="margin-top:26px"><tr><td>Fait à {{ $company->city ?: '…………' }}, le {{ now()->format('d/m/Y') }}</td><td class="r">Signature et cachet</td></tr></table>
</body></html>
