<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>جدول اليوم {{ $sheet['date'] }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 10pt; color: #14202b; direction: rtl; }
        .sheet { width: 100%; }
        .top { border: 1px solid #cdd5db; border-bottom: 3px solid #f2b705; padding: 6px 8px; margin-bottom: 8px; color: #16324a; }
        .top span { margin-left: 14px; }
        table.grid { width: 100%; border-collapse: collapse; }
        table.grid th, table.grid td { border: 1px solid #cdd5db; padding: 4px 6px; text-align: right; }
        table.grid th.shift-name { background: #f3f5f7; font-weight: bold; color: #16324a; }
        table.grid th.code { background: #f3f5f7; font-weight: bold; color: #b07d00; text-align: center; width: 14%; }
        table.grid td.name { font-weight: bold; }
        table.grid td.code { color: #c62828; font-weight: bold; text-align: center; width: 14%; }
        table.grid td.leave { background: #fff7e0; }
        .tag { font-size: 8pt; color: #ffffff; background: #16324a; padding: 0 4px; margin-right: 4px; }
        .covers { margin-top: 10px; border: 1px solid #cdd5db; padding: 6px 8px; }
        .covers-title { font-weight: bold; color: #16324a; margin-bottom: 4px; }
        .cover-row { padding: 3px 0; border-bottom: 1px dotted #cdd5db; }
        .meta { color: #566774; font-size: 9pt; }
        .muted { color: #566774; }
    </style>
</head>
<body>
    @include('reports.daily-sheet-body', ['sheet' => $sheet])
</body>
</html>
