{{-- The look of the printed sheet. It stays plain, because the PDF maker reads it too: no variables, flex or grid. --}}
<style>
    .sheet-table { width: 100%; border-collapse: collapse; table-layout: fixed; direction: rtl; color: #000000; background: #ffffff; font-size: 14px; }
    .sheet-table th, .sheet-table td { border: 1px solid #000000; height: 28px; padding: 2px 6px; vertical-align: middle; text-align: center; font-weight: normal; }
    .sheet-table td.name { text-align: right; }
    .sheet-table thead th { background: #d9d9d9; font-weight: bold; }
    .sheet-table thead th.group, .sheet-table td.code { color: #e00000; font-weight: bold; }
    .sheet-table td.reason { font-size: 12px; padding: 2px; }
    .sheet-table .label, .sheet-table .value { font-weight: bold; }
    .sheet-table .tag { font-size: 11px; color: #555555; }
    .sheet-table td.noted { background: #fff27a; font-weight: bold; }
    .sheet-off { margin-top: 12px; }
</style>
