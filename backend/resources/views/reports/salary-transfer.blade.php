@php $m = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.g th.r { text-align: right; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('ORDRE DE VIREMENT DES SALAIRES')</h1>
<div class="sub">{{ $run->number }} · {{ $label }}</div>
<p>@t('À l\'attention de {a}{b}', $account->bank?->name, $account->branch ? ' — '.$account->branch : '').</p>
<p>@t('Par le débit de notre compte RIB') <strong>{{ $account->rib }}</strong>, @t('veuillez virer le {a} les montants suivants', \Carbon\Carbon::parse($date)->format('d/m/Y')) :</p>
<table class="g">
  <tr><th style="width:5%">#</th><th style="width:14%">@tb('Matricule')</th><th>@tb('Bénéficiaire')</th><th style="width:28%">@tb('RIB')</th><th class="r" style="width:16%">@tb('Montant (TND)')</th></tr>
  @foreach ($d['lines'] as $l)
    <tr><td>{{ $loop->iteration }}</td><td>{{ $l['code'] }}</td><td>{{ $l['name'] }}</td><td>{{ $l['rib'] }}</td><td class="r">{{ $m($l['amount']) }}</td></tr>
  @endforeach
  <tr class="tot"><td colspan="4">@t('Total') — {{ $d['count'] }} @t('virement(s)')</td><td class="r">{{ $m($d['total']) }}</td></tr>
</table>
<p>@t('Soit la somme de') : <strong>{{ \App\Support\PrintLang::words($d['total']) }}</strong>.</p>
<table class="head" style="margin-top:26px"><tr><td>@t('Fait à {a}, le {b}', $company->city ?: '…………', now()->format('d/m/Y'))</td><td class="r">@t('Signature et cachet')</td></tr></table>
</body></html>
