<style>
  @page { margin: 26px 30px; }
  body { font-family: DejaVu Sans, sans-serif; color: #111827; font-size: 9.5px; }
  h1 { font-size: 15px; text-align: center; margin: 4px 0 2px; } .sub { text-align: center; color: #4b5563; font-size: 9px; margin-bottom: 10px; }
  table { width: 100%; border-collapse: collapse; } .r { text-align: right; }
  .g td, .g th { border: 1px solid #9ca3af; padding: 3px 5px; } .g th { background: #f3f4f6; text-align: left; font-size: 8.5px; }
  .sec td { background: #e5e7eb; font-weight: bold; } .tot td { font-weight: bold; background: #f9fafb; } .ind td:first-child { padding-left: 14px; }
  .muted { color: #6b7280; } .head td { border: none; padding: 0; }
</style>
<table class="head"><tr><td><strong>{{ $company->legal_name ?: $company->trade_name }}</strong><br>@t('MF') : {{ $company->fullTaxId() }}</td>
  <td class="r muted">@t('Édité le {a}', now()->format('d/m/Y')) — @t('Intelligent ERP')</td></tr></table>
