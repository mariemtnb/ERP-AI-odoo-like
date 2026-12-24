<!DOCTYPE html><html><head><meta charset="utf-8">
<style>
  @page { margin: 0; }
  body { margin: 0; font-family: DejaVu Sans, sans-serif; color: #000; }
  div { position: absolute; white-space: nowrap; line-height: 1; }
</style></head><body>
@foreach ($items as $i)
<div style="left: {{ $i['x'] }}mm; top: {{ $i['y'] }}mm; width: {{ $i['width'] }}mm; font-size: {{ $i['size'] }}pt; text-align: {{ $i['rtl'] ? 'right' : 'left' }};{{ $frames ? ' outline: 0.3pt solid #999;' : '' }}">{{ $i['text'] }}</div>
@endforeach
</body></html>
