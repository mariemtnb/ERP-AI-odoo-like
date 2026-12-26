@php $q = fn ($n) => \App\Support\ActivityLabels::show($n, 'qty'); $m = fn ($n) => number_format((float) $n, 3, ',', ' '); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.box td { border: 1px solid #9ca3af; height: 70px; vertical-align: top; padding: 5px; width: 50%; }</style></head><body>
@include('reports._fs-style')
<h1>@tb('BON DE RETOUR FOURNISSEUR')</h1><div class="sub">@t('N° {a}', $r->number) · {{ $r->return_date->format('d/m/Y') }}</div>
<table class="g" style="margin-bottom:10px">
  <tr><th style="width:22%">@tb('Fournisseur')</th><td>{{ $r->supplier?->name }}{{ $r->supplier?->tax_id ? ' — '.\App\Support\PrintLang::text('MF').' : '.$r->supplier->tax_id : '' }}</td></tr>
  <tr><th>@tb('Adresse')</th><td>{{ $r->supplier?->address ?: '—' }}</td></tr>
  <tr><th>@tb('Commande')</th><td>{{ $r->purchaseOrder?->number }}{{ $r->bill ? ' — '.\App\Support\PrintLang::text('Facture').' '.($r->bill->supplier_ref ?: $r->bill->number) : '' }}</td></tr>
  <tr><th>@tb('Motif du retour')</th><td>{{ $r->reason }}</td></tr>
  <tr><th>@tb('Demande')</th><td>@t($r->replacement ? 'Remplacement de la marchandise' : ($r->bill ? 'Avoir du montant ci-dessous' : 'Marchandise à ne pas facturer')){{ $r->credit_ref ? ' — '.$r->credit_ref : '' }}</td></tr>
</table>
<table class="g"><tr><th style="width:5%">#</th><th>@tb('Référence')</th><th>@tb('Désignation')</th><th class="r">@tb('Quantité')</th><th class="r">@tb('Prix unitaire TTC')</th><th class="r">@tb('Total TTC')</th></tr>
  @foreach ($r->lines as $l)<tr><td>{{ $loop->iteration }}</td><td>{{ $l->product?->sku }}</td><td>{{ $l->product?->name }}</td><td class="r">{{ $q($l->quantity) }}</td><td class="r">{{ $m($l->unit_price) }}</td><td class="r">{{ $m($l->subtotal()) }}</td></tr>@endforeach
  <tr class="tot"><td colspan="5" class="r">@t('Total HT')</td><td class="r">{{ $m((float) $r->total_amount - (float) $r->vat_amount) }}</td></tr>
  <tr class="tot"><td colspan="5" class="r">@t('TVA')</td><td class="r">{{ $m($r->vat_amount) }}</td></tr>
  <tr class="tot"><td colspan="5" class="r">@t('Total TTC')</td><td class="r">{{ $m($r->total_amount) }}</td></tr>
</table>
<table class="box" style="margin-top:22px"><tr><td>@t('Remis par (nom et signature)')</td><td>@t('Reçu par (nom, date et signature)')</td></tr></table>
</body></html>
