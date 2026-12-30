<html>
<head>
    <style>
        body { font-family: Helvetica, Arial, sans-serif; color: #333; line-height: 1.5; margin: 40px; }
        h1 { color: #7A1C1C; font-size: 20px; }
        h2 { color: #15294D; font-size: 13px; letter-spacing: 0.04em; margin: 18px 0 6px; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { border: 1px solid #ddd; padding: 10px; text-align: left; font-size: 12px; }
        th { background-color: #f8f9fa; color: #333; }
        .montant { text-align: right; }
        .total { text-align: right; font-size: 14px; font-weight: bold; margin-top: 20px; }
        .parties { width: 100%; margin-top: 14px; }
        .party { width: 48%; display: inline-block; vertical-align: top; }
        .party h3 { font-size: 12px; color: #15294D; text-transform: uppercase; letter-spacing: 0.06em; margin: 0 0 6px; border-bottom: 1px solid #15294D; padding-bottom: 3px; }
        .party p { font-size: 11px; color: #444; margin: 0 0 2px; line-height: 1.6; }
        .note { font-size: 10px; color: #555; line-height: 1.6; margin-top: 14px; }
        .admin { background-color: #fdf8ec; }
    </style>
</head>
<body>
    <div style="border-bottom: 2px solid #15294D; padding-bottom: 10px; margin-bottom: 18px;">
        <div style="font-size: 15px; font-weight: bold; color: #15294D; letter-spacing: 0.06em;">FEDPAWA CORPORATE SOLUTIONS SARL</div>
        <div style="font-size: 11px; color: #555; line-height: 1.6;">
            NIU : M09261890362B<br>
            RCCM : CM-DLA-01-2026-B13-00767<br>
            Siège Social : Douala - Logpom (Immeuble Pharmacie de Logpom), Cameroun<br>
            contact@fedpawa.com
        </div>
    </div>
    <h1>FACTURE / REÇU DE PAIEMENT</h1>
    <p><strong>Facture N° :</strong> {{ $invoice_number ?? 'FAC-2026-001' }}</p>
    <p><strong>Date :</strong> {{ now()->format('d/m/Y') }}</p>

    <div class="parties">
        <div class="party">
            <h3>Facturé à</h3>
            <p><strong>{{ $client_name }}</strong></p>
            @if (!empty($client_phone))
            <p>Tél. : {{ $client_phone }}</p>
            @endif
            @if (!empty($client_email))
            <p>E-mail : {{ $client_email }}</p>
            @endif
            @if (!empty($client_address))
            <p>Adresse : {{ $client_address }}</p>
            @endif
        </div>
    </div>

    <h2>HONORAIRES FEDPAWA — payés en ligne</h2>
    <table>
        <thead>
            <tr><th>Désignation</th><th class="montant">Montant (FCFA)</th></tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ $honoraire_libelle ?? 'Honoraires FEDPAWA' }} — {{ $service_label ?? 'Prestation & Services FEDPAWA Corporate Solutions' }}</td>
                <td class="montant">{{ number_format($amount ?? 50000, 0, ',', ' ') }}</td>
            </tr>
        </tbody>
    </table>

    @if (!empty($lignes_admin))
    <h2>FRAIS ADMINISTRATIFS OFFICIELS — facturés au coût réel</h2>
    <table>
        <thead>
            <tr><th>Désignation</th><th class="montant">Montant (FCFA)</th></tr>
        </thead>
        <tbody>
            @foreach ($lignes_admin as $ligne)
            <tr class="admin">
                <td>
                    {{ $ligne['label'] }}
                    @if (!empty($ligne['detail']))<br><span style="font-size:10px;color:#666;">{{ $ligne['detail'] }}</span>@endif
                </td>
                <td class="montant">
                    @if ($ligne['montant'] !== null)
                        {{ number_format((float) $ligne['montant'], 0, ',', ' ') }}
                    @else
                        Coût réel
                    @endif
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <div class="total">Total Payé (honoraires) : {{ number_format($amount ?? 50000, 0, ',', ' ') }} FCFA</div>

    <p class="note">
        {{ $note_admin ?? "Les frais administratifs sont des frais officiels (CFCE, enregistrement, timbres, DGI, OAPI) facturés au coût réel, sur présentation des justificatifs. Ils sont distincts des honoraires FEDPAWA." }}
    </p>
</body>
</html>
