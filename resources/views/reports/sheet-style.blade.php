{{-- The look of the printed sheet. It stays plain, because the PDF maker reads it too: no variables, flex or grid.
     Takes $size, 1 for the full size and less to fit more on a page. --}}
@php($size = $size ?? 1)
<style>
    .sheet-table { width: 100%; border-collapse: collapse; table-layout: fixed; direction: rtl; color: #000000; background: #ffffff; font-size: {{ 14 * $size }}px; }
    .sheet-table th, .sheet-table td { border: 1px solid #000000; height: {{ 28 * $size }}px; padding: {{ 2 * $size }}px 6px; vertical-align: middle; text-align: center; font-weight: normal; }
    .sheet-table td.name { text-align: right; }
    .sheet-table thead th { background: #d9d9d9; font-weight: bold; }
    .sheet-table thead th.group, .sheet-table td.code { color: #e00000; font-weight: bold; }
    .sheet-table td.letter { padding: 2px; font-weight: bold; }
    .sheet-table td.reason { font-size: {{ 12 * $size }}px; padding: 2px; }
    .sheet-table .label, .sheet-table .value { font-weight: bold; }
    .sheet-table .tag { color: #333333; }
    .sheet-table td.noted { background: #fff27a; font-weight: bold; }
    .sheet-table td.cut { background: #a9d8ff; font-weight: bold; line-height: 1.5; }
    .sheet-off { margin-top: 12px; }
</style>
