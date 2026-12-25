<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    @include('reports.list-style')
</head>
<body>
    <div class="header">
        <h1>{{ $title }}</h1>
        <div class="muted">{{ $period }} — تاريخ التقرير: <span dir="ltr">{{ $generatedAt }}</span></div>
    </div>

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
                        <td class="{{ is_numeric($cell) ? 'number' : '' }}">{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headings) }}" class="empty">لا توجد بيانات في هذه الفترة.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
