<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول اليوم {{ $sheet['date'] }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 11pt; color: #14202b; direction: rtl; }
        .sheet { width: 100%; }
        .head { border-bottom: 3px solid #f2b705; padding-bottom: 6px; margin-bottom: 10px; }
        .day { font-size: 18pt; font-weight: bold; color: #16324a; }
        .date, .sup { color: #566774; font-size: 10pt; }
        .shift { margin-bottom: 10px; border: 1px solid #cdd5db; padding: 6px 8px; }
        .shift-title { font-weight: bold; font-size: 12pt; margin-bottom: 4px; color: #16324a; }
        .shift-group { font-weight: bold; font-size: 11pt; margin-bottom: 2px; color: #b07d00; }
        .row { padding: 3px 0; border-bottom: 1px dotted #cdd5db; }
        .name { font-weight: bold; margin-left: 8px; }
        .meta { color: #566774; font-size: 10pt; }
        .muted { color: #566774; }
    </style>
</head>
<body>
    @include('reports.daily-sheet-body', ['sheet' => $sheet])
</body>
</html>
