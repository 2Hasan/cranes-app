{{-- The look of the duties sheet, as the one made by hand. It stays plain, because the PDF maker reads it too. Takes
     $size, 1 for the full size and less to fit more on a page. --}}
@php($size = $size ?? 1)
<style>
    .duty-table { width: 100%; border-collapse: collapse; table-layout: fixed; direction: rtl; color: #000000; background: #ffffff; font-size: {{ 14 * $size }}px; }
    .duty-table th, .duty-table td { border: 1px solid #000000; height: {{ 25 * $size }}px; padding: {{ 2 * $size }}px 5px; vertical-align: middle; text-align: center; font-weight: bold; }
    .duty-table th { background: #c4c4c4; }
    .duty-table td.duty-code { text-align: left; }
    .duty-table td.noted { background: #fff27a; }
    .duty-next { margin-top: {{ 16 * $size }}px; }
    .duty-foot { width: 100%; margin-top: 8px; direction: rtl; color: #000000; font-size: 12px; }
</style>
