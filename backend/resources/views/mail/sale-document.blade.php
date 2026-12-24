<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>
<body style="margin:0;background:#f5f8f6;font-family:Arial,Helvetica,sans-serif;color:#13211c;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="padding:24px 0;">
    <tr><td align="center">
      <table role="presentation" width="560" cellpadding="0" cellspacing="0"
             style="background:#ffffff;border:1px solid #e2e9e5;border-radius:14px;overflow:hidden;">
        <tr><td style="background:#0e7c5a;color:#ffffff;padding:20px 28px;font-size:18px;font-weight:bold;">
          {{ $text['label'] }} {{ $sale->number }}
        </td></tr>
        <tr><td style="padding:28px;">
          <p style="margin:0 0 14px;font-size:15px;">{{ $text['hello'] }} {{ $sale->customer?->name }},</p>
          <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">
            {{ $text['body'] }}
          </p>
          <p style="margin:0 0 22px;font-size:15px;line-height:1.6;">
            <strong>{{ $sale->number }} — {{ number_format((float) $sale->total_amount, 3, ',', ' ') }} TND</strong>
            @if ($kind === 'quote' && $sale->quote_valid_until)<br>{{ $text['until'] }} {{ $sale->quote_valid_until->format('d/m/Y') }}@endif
          </p>
          <p style="margin:0 0 22px;">
            <a href="{{ $portalUrl }}"
               style="background:#0e7c5a;color:#ffffff;text-decoration:none;padding:11px 20px;border-radius:8px;font-size:15px;display:inline-block;">
              {{ $text['button'] }}
            </a>
          </p>
          <p style="margin:0;font-size:12px;color:#58665f;word-break:break-all;">
            {{ $text['link'] }}<br>{{ $portalUrl }}
          </p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
