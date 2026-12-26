@php
  use App\Support\ActivityLabels as L;
  $right = fn ($t) => in_array($t, ['money', 'int', 'qty', 'percent', 'change', 'mixed'], true);
  $day = fn ($x) => \Carbon\Carbon::parse($x)->format('d/m/Y');
@endphp
<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>
@include('reports._fs-style')
<h1>@tb(L::TITLES[$d['kind']])</h1>
<div class="sub">@if ($d['from']) @t('Du {a} au {b}', $day($d['from']), $day($d['to'])) @else @t('Situation au {a}', now('Africa/Tunis')->format('d/m/Y')) @endif</div>
@if ($d['cards'])
<table class="g" style="margin-bottom:10px"><tr>@foreach ($d['cards'] as [$key, $value, $type])<td style="text-align:center">@tb(L::WORDS['card'][$key])<br><strong>{{ L::show($value, $type) }}</strong></td>@endforeach</tr></table>
@endif
<table class="g">
  <thead><tr>@foreach ($d['columns'] as $c)<th @if($right($c['type'])) class="r" @endif>@tb(L::COLUMNS[$c['key']])</th>@endforeach</tr></thead>
  <tbody>
  @forelse ($d['rows'] as $r)
    <tr>@foreach ($d['columns'] as $c)<td @if($right($c['type'])) class="r" @endif>@if (isset(L::WORDS[$c['type']]) && $r[$c['key']] !== null)@t(L::show($r[$c['key']], $c['type']))@else{{ L::show($r[$c['key']], $c['type'], $r) }}@endif</td>@endforeach</tr>
  @empty
    <tr><td colspan="{{ count($d['columns']) }}">@t('Rien à signaler sur cette période.')</td></tr>
  @endforelse
  @if ($d['totals'] && $d['rows'])
    <tr class="tot">@foreach ($d['columns'] as $i => $c)<td @if($right($c['type'])) class="r" @endif>@if ($i === 0)@t('Total')@elseif (array_key_exists($c['key'], $d['totals'])){{ L::show($d['totals'][$c['key']], $c['type']) }}@endif</td>@endforeach</tr>
  @endif
  </tbody>
</table>
</body></html>
