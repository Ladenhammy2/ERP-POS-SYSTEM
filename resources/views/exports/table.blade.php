<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1e293b; margin: 16px; }
        h1 { font-size: 14px; margin-bottom: 2px; }
        .meta { font-size: 9px; color: #64748b; margin-bottom: 10px; }
        table { border-collapse: collapse; width: 100%; }
        th { background: #4f46e5; color: #fff; font-size: 8px; padding: 4px 5px; text-align: left; }
        td { border-bottom: 1px solid #e2e8f0; padding: 4px 5px; font-size: 8.5px; }
        tr:nth-child(even) td { background: #f8fafc; }
        /* Page-sized tables: dompdf re-flows a page-spanning table once per
           emitted page (quadratic on large sets). Tables that each fit one
           page and carry their own break render near-linearly. */
        .page-table { page-break-inside: avoid; page-break-after: always; }
        .page-table:last-child { page-break-after: auto; }
    </style>
    @if($autoPrint)
    <script>window.onload = function () { window.print(); };</script>
    @endif
</head>
<body>
    @if($showTitle ?? true)
    <h1>{{ $title }}</h1>
    <div class="meta">Exported {{ now()->format('Y-m-d H:i') }} &middot; {{ $recordCount ?? count($rows) }} record{{ ($recordCount ?? count($rows)) === 1 ? '' : 's' }}</div>
    @endif
    @forelse(array_chunk($rows, $rowsPerPage ?? 40) as $group)
    <table class="page-table">
        <thead>
            <tr>
                @foreach($columns as $label)
                    <th>{{ $label }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($group as $row)
                <tr>
                    @foreach($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    @empty
    <table>
        <tr><td colspan="{{ count($columns) }}" style="text-align:center;color:#94a3b8;padding:12px;">No records found.</td></tr>
    </table>
    @endforelse
</body>
</html>
