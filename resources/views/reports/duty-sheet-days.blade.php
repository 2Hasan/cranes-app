{{-- The duties of several days, a page for each. Needs: $sheets (days of DutySheet) and $size (see duty-style). --}}
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <title>واجب الرافعات {{ $sheets[0]['date'] ?? '' }}</title>
    <style>
        body { font-family: dejavusans, sans-serif; color: #000000; direction: rtl; }
    </style>
    @include('reports.duty-style')
</head>
<body>
    @foreach ($sheets as $sheet)
        <div style="{{ $loop->last ? '' : 'page-break-after: always;' }}">
            @include('reports.duty-sheet', ['sheet' => $sheet])
        </div>
    @endforeach
</body>
</html>
