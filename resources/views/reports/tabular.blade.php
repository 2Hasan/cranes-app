<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 9pt; color: #14202b; direction: rtl; }
        h1 { font-size: 14pt; color: #16324a; margin: 0 0 4px 0; }
        .meta { color: #566774; font-size: 8pt; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #16324a; color: #ffffff; padding: 4px; font-weight: bold; text-align: right; }
        td { border-bottom: 1px solid #cdd5db; padding: 4px; text-align: right; }
        tr:nth-child(even) td { background: #f5f7f9; }
        .ltr { direction: ltr; text-align: center; }
        .empty { color: #566774; padding: 6px 0; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="meta" dir="ltr">{{ $period }} · {{ $generatedAt }}</div>

    <table>
        <thead>
            <tr>
                @foreach ($headings as $heading)
                    <th>{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td class="{{ is_numeric($cell) ? 'ltr' : '' }}">{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headings) }}" class="empty">لا توجد بيانات في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
