<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول الأسبوع {{ $sheets[0]['date'] ?? '' }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 10pt; color: #000000; direction: rtl; }
        .sheet-table { font-size: 10pt; }
    </style>
    @include('reports.sheet-style')
</head>
<body>
    @foreach ($sheets as $sheet)
        <div style="{{ $loop->last ? '' : 'page-break-after: always;' }}">
            @include('reports.daily-sheet-body', ['sheet' => $sheet])
        </div>
    @endforeach
</body>
</html>
