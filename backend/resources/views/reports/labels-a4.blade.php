@php $ar = fn ($t) => \App\Support\ArabicShaper::visual((string) $t); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>
  /* 24 labels of 70 × 37 mm on an A4 sheet (3 × 8). */
  @page { margin: 0; }
  body { margin: 0; font-family: DejaVu Sans, sans-serif; color: #000; }
  .page { position: relative; width: 210mm; height: 296mm; page-break-after: always; } .page.last { page-break-after: auto; }
  .l { position: absolute; width: 70mm; height: 37mm; text-align: center; overflow: hidden; }
  .n { font-size: 8px; font-weight: bold; padding: 4mm 5mm 0; height: 6mm; line-height: 3mm; overflow: hidden; }
  .b { width: 48mm; height: 13mm; margin-top: 1mm; } .c { font-size: 8px; letter-spacing: 1px; } .p { font-size: 11px; font-weight: bold; }
</style></head><body>
@foreach (array_chunk($labels, 24) as $sheet)
  <div class="page{{ $loop->last ? ' last' : '' }}">
  @foreach ($sheet as $i => $l)
    <div class="l" style="left: {{ ($i % 3) * 70 }}mm; top: {{ intdiv($i, 3) * 37 }}mm">
      <div class="n">{{ $ar(mb_strimwidth($l['name'], 0, 60, '…')) }}</div>
      <img class="b" src="{{ $l['img'] }}"><div class="c">{{ $l['code'] }}</div>
      @if ($price)<div class="p">{{ number_format((float) $l['price'], 3, ',', ' ') }} DT</div>@endif
    </div>
  @endforeach
  </div>
@endforeach
</body></html>
