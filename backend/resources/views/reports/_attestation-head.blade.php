<table class="head"><tr>
  <td><strong style="font-size:13px;color:#111827">{{ $company->legal_name ?: $company->trade_name }}</strong><br>
    {{ $company->address }}<br>{{ $company->postal_code }} {{ $company->city }}<br>
    @if ($company->fullTaxId())
      @t('MF') : {{ $company->fullTaxId() }}<br>
    @endif
    @if ($company->cnss_employer_number)
      @t('N° employeur CNSS') : {{ $company->cnss_employer_number }}
    @endif
  </td>
  <td class="r">{{ $company->city ?: '' }}{{ $company->city ? ', ' : '' }}@t('le {a}', $date->format('d/m/Y'))</td>
</tr></table>
