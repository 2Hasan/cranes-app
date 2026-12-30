{{-- Under the duties: the day the sheet was made and the code of the form. --}}
<table class="duty-foot" style="width: 100%; font-size: 12px">
    <tr>
        <td style="text-align: right">تاريخ الإعداد {{ now()->format('j/n/Y') }}</td>
        <td style="text-align: left" dir="ltr">{{ \App\Services\SheetLayout::DUTY_FORM }}</td>
    </tr>
</table>
