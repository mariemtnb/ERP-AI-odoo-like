@php $q = fn ($n) => \App\Support\ActivityLabels::show($n, 'qty'); $states = ['pending' => 'En attente', 'approved' => 'Approuvée', 'rejected' => 'Refusée', 'ordered' => 'Commandée', 'cancelled' => 'Annulée']; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>.box td { border: 1px solid #9ca3af; height: 60px; vertical-align: top; padding: 5px; width: 50%; }</style></head><body>
@include('reports._fs-style')
<h1>@tb("DEMANDE D'ACHAT")</h1><div class="sub">@t('N° {a}', $r->number) · {{ $r->created_at->timezone('Africa/Tunis')->format('d/m/Y') }} · @t($states[$r->status])</div>
<table class="g" style="margin-bottom:10px">
  <tr><th style="width:22%">@tb('Demandeur')</th><td>{{ \App\Models\Remark::person($r->requester) }}</td><th style="width:22%">@tb('Pour le')</th><td>{{ $r->needed_by?->format('d/m/Y') ?? '—' }}</td></tr>
  <tr><th>@tb('Motif')</th><td colspan="3">{{ $r->reason }}</td></tr>
  @if ($r->decider)<tr><th>@tb('Décision de')</th><td>{{ \App\Models\Remark::person($r->decider) }} — {{ $r->decided_at?->timezone('Africa/Tunis')->format('d/m/Y') }}</td><th>@tb('Commentaire')</th><td>{{ $r->decision_note ?: '—' }}</td></tr>@endif
  @if ($r->purchaseOrder || $r->rfq)<tr><th>@tb('Suite donnée')</th><td colspan="3">{{ $r->purchaseOrder?->number ?? $r->rfq?->number }}</td></tr>@endif
</table>
<table class="g"><tr><th style="width:5%">#</th><th>@tb('Référence')</th><th>@tb('Désignation')</th><th class="r">@tb('Quantité')</th><th class="r">@tb('En stock')</th><th>@tb('Observations')</th></tr>
  @foreach ($r->lines as $l)<tr><td>{{ $loop->iteration }}</td><td>{{ $l->product?->sku }}</td><td>{{ $l->product?->name }}</td><td class="r">{{ $q($l->quantity) }}</td><td class="r">{{ $q($l->product?->quantity_in_stock) }}</td><td>{{ $l->note }}</td></tr>@endforeach
</table>
<table class="box" style="margin-top:22px"><tr><td>@t('Demandeur (signature)')</td><td>@t('Responsable (signature)')</td></tr></table>
</body></html>
