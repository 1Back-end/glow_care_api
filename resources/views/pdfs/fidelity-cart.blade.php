<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Carte de fidélité</title>

    <style>
        @page { size: 148mm 85mm; margin: 0; }

        * { margin: 0; padding: 0; }

        html, body {
            width: 148mm;
            background-color: #e9ddd0;
            color: #1a1a1a;
            font-family: "Times", "DejaVu Serif", serif;
        }

        .card {
            width: 148mm;
            height: 84mm;
            background-color: #e9ddd0;
            text-align: center;
            overflow: hidden;
            position: relative;
        }

        .title {
            padding-top: 8mm;
            font-size: 30px;
            font-weight: bold;
            letter-spacing: 4px;
            text-transform: uppercase;
            color: #111111;
        }

        .subtitle {
            padding-top: 6mm;
            font-size: 17px;
            font-style: italic;
            color: #1a1a1a;
        }

        .circles {
            width: 112mm;
            margin: 9mm auto 0 auto;
            border-collapse: collapse;
        }
        .circles td { width: 20%; text-align: center; vertical-align: middle; }

        .circle {
            width: 15mm;
            height: 15mm;
            margin: 0 auto;
            border: 0.5mm solid #1a1a1a;
            border-radius: 50%;
            text-align: center;
        }
        .circle img {
            width: 8.5mm;
            height: 8.5mm;
            margin-top: 3.3mm;
        }

        .footer {
            position: absolute;
            bottom: 6mm;
            left: 0;
            width: 148mm;
            text-align: center;
            font-size: 11px;
            letter-spacing: 1px;
            line-height: 1.7;
            color: #1a1a1a;
        }
    </style>
</head>
<body>

@php
    $total = 5;

    $count  = (int) ($client->count_prestations ?? 0);
    $filled = $count % $total;
    if ($filled === 0 && $count > 0) {
        $filled = $total;
    }
    $heartSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#111111" d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/></svg>';
    $heart = 'data:image/svg+xml;base64,' . base64_encode($heartSvg);

    $name  = trim($client->full_name ?? '') ?: 'Mr/Mme';
    $phone = $establishment->phone ?? $establishment->telephone ?? '';
@endphp

<div class="card">

    <div class="title">Carte de fidélité</div>

    <div class="subtitle">{{ $name }}, merci pour votre fidélité</div>

    <table class="circles">
        <tr>
            @for ($i = 1; $i <= $total; $i++)
                <td>
                    <div class="circle">
                        @if ($i <= $filled)
                            <img src="{{ $heart }}" alt="">
                        @endif
                    </div>
                </td>
            @endfor
        </tr>
    </table>

    <div class="footer">
        {{ $establishment->name }}<br>
        @if($phone) Tel: {{ $phone }} @endif
    </div>

</div>

</body>
</html>
