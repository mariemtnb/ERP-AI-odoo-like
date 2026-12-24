@php $ar = fn ($t) => \App\Support\ArabicShaper::visual((string) $t); @endphp
<!DOCTYPE html><html><head><meta charset="utf-8"><style>
  /* One label of 50 × 30 mm per page, for a label printer. */
  @page { margin: 0; }
  body { margin: 0; font-family: DejaVu Sans, sans-serif; color: #000; }
  .l { position: relative; width: 50mm; height: 29mm; text-align: center; overflow: hidden; page-break-after: always; } .l.last { page-break-after: auto; }
  .n { font-size: 7px; font-weight: bold; padding: 1.5mm 2mm 0; height: 6mm; line-height: 3mm; overflow: hidden; }
  .b { width: 44mm; height: 11mm; margin-top: .5mm; } .c { font-size: 7px; letter-spacing: 1px; } .p { font-size: 9px; font-weight: bold; }
</style></head><body>
@foreach ($labels as $l)
  <div class="l{{ $loop->last ? ' last' : '' }}">
    <div class="n">{{ $ar(mb_strimwidth($l['name'], 0, 50, '…')) }}</div>
    <img class="b" src="{{ $l['img'] }}"><div class="c">{{ $l['code'] }}</div>
    @if ($price)<div class="p">{{ number_format((float) $l['price'], 3, ',', ' ') }} DT</div>@endif
  </div>
@endforeach
</body></html>
