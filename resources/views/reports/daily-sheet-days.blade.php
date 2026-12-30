{{-- The sheets of several days. Needs: $pages, the days on each page, and $size (see sheet-style). Takes $withOff. --}}
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول النوبات {{ $pages[0][0]['date'] ?? '' }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 10pt; color: #000000; direction: rtl; }
        .sheet-next { margin-top: {{ 28 * $size }}px; }
    </style>
    @include('reports.sheet-style')
</head>
<body>
    @foreach ($pages as $sheets)
        <div style="{{ $loop->last ? '' : 'page-break-after: always;' }}">
            @foreach ($sheets as $sheet)
                <div class="{{ $loop->first ? '' : 'sheet-next' }}">
                    @include('reports.daily-sheet-body', ['sheet' => $sheet])
                </div>
            @endforeach
        </div>
    @endforeach
</body>
</html>
