@php use App\Support\ActivityLabels as L; $day = fn ($x) => $x ? \Carbon\Carbon::parse($x)->format('d/m/Y') : '—'; @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb('REMARQUES ET RÉCLAMATIONS')</h1>
<div class="sub">@if ($from && $to) @t('Du {a} au {b}', $day($from), $day($to)) @else @t('Situation au {a}', now('Africa/Tunis')->format('d/m/Y')) @endif</div>
<table class="g">
  <thead><tr><th>@tb('Numéro')</th><th>@tb('Date')</th><th>@tb('Type')</th><th>@tb('Sujet')</th><th style="width:30%">@tb('Remarque')</th><th>@tb('Auteur')</th><th>@tb('Priorité')</th><th>@tb('État')</th><th style="width:20%">@tb('Réponse')</th></tr></thead>
  <tbody>
  @forelse ($rows as $r)
    <tr><td>{{ $r->number }}</td><td>{{ $day($r->remark_date) }}</td><td>@t(L::WORDS['kind'][$r->kind])</td><td>@t(L::WORDS['subject'][$r->subject_type]) : {{ $names["{$r->subject_type}:{$r->subject_id}"] ?? '—' }}</td>
      <td><strong>{{ $r->title }}</strong>@if ($r->body)<br>{!! nl2br(e($r->body)) !!}@endif</td><td>{{ \App\Models\Remark::person($r->author) }}</td><td>@t(L::WORDS['priority'][$r->priority])</td>
      <td>@t(L::WORDS['remark_status'][$r->status])@if ($r->isLate())<br>@t('En retard')@endif</td><td>{!! nl2br(e($r->resolution ?? '')) !!}</td></tr>
  @empty
    <tr><td colspan="9">@t('Rien à signaler sur cette période.')</td></tr>
  @endforelse
  </tbody>
</table>
</body></html>
