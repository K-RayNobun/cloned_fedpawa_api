{{-- Étape 5 (flux nominal) : contrat signé + paiement confirmé — preuve de souscription.
    Variables : client_nom, dossier_id, flow_token, pack, montant_contrat, montant_paye,
    transaction_id, ip_signature, horodatage_signature, hash_sha256, lien_espace_client --}}
@extends('emails.layout')

@section('titre_page')
Votre contrat signé et preuve de souscription — dossier #{{ $dossier_id ?? 'non défini' }} — FEDPAWA
@endsection

@section('preheader')
Félicitations {{ $client_nom ?? '' }} ! Votre paiement est confirmé et votre contrat (dossier #{{ $dossier_id ?? '' }}) est signé. Votre service est activé.
@endsection

@section('content')

<div class="em-kicker" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:#15294D;margin-bottom:14px;">Souscription finalisée</div>
<h1 class="em-h1" style="margin:0 0 20px;font-family:'Playfair Display',Georgia,'Times New Roman',serif;font-size:26px;font-weight:700;line-height:1.25;color:#0A1424;">Félicitations {{ $client_nom ?? '' }} !</h1>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;"><tr><td class="em-banner-ok" style="background-color:#EAF5EF;border-left:4px solid #1E7D4F;border-radius:8px;padding:14px 18px;"><div class="em-banner-ok-t" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;font-weight:700;color:#1E7D4F;margin-bottom:4px;">Paiement confirmé — contrat signé</div><div class="em-banner-ok-p" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;line-height:1.6;color:#1E293B;">Votre paiement de <strong>{{ $montant_paye ?? '—' }}</strong> est confirmé et votre contrat (dossier <strong>#{{ $dossier_id ?? '—' }}</strong>) est signé électroniquement le {{ $horodatage_signature ?? '—' }}. Votre service est activé.</div></td></tr></table>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;color:#1E293B;">
    <tr><td style="padding:6px 0;color:#64748B;">Pack</td><td style="padding:6px 0;text-align:right;font-weight:600;">{{ $pack ?? '—' }}</td></tr>
    <tr><td style="padding:6px 0;color:#64748B;">Montant du contrat</td><td style="padding:6px 0;text-align:right;font-weight:600;">{{ $montant_contrat ?? '—' }}</td></tr>
    <tr><td style="padding:6px 0;color:#64748B;">Montant payé</td><td style="padding:6px 0;text-align:right;font-weight:600;">{{ $montant_paye ?? '—' }}</td></tr>
    <tr><td style="padding:6px 0;color:#64748B;">Transaction</td><td style="padding:6px 0;text-align:right;font-weight:600;">{{ $transaction_id ?? '—' }}</td></tr>
    <tr><td style="padding:6px 0;color:#64748B;">Empreinte SHA-256 du contrat signé</td><td style="padding:6px 0;text-align:right;font-family:monospace;font-size:11px;word-break:break-all;">{{ $hash_sha256 ?? '—' }}</td></tr>
</table>

<p class="em-p" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:1.7;color:#1E293B;">Ce message vaut <strong>preuve de souscription</strong> : la signature électronique (dessin manuscrit + code OTP) a été enregistrée et le contrat est scellé. Retrouvez votre contrat signé et vos documents dans votre espace client.</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:8px 0 24px;"><tr><td align="center" bgcolor="#15294D" class="em-cta-td" style="background-color:#15294D;"><a href="{{ $lien_espace_client ?? '#' }}" class="em-btn" style="display:inline-block;background-color:#15294D;color:#FFFFFF;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;font-weight:700;letter-spacing:2px;text-transform:uppercase;text-decoration:none;padding:16px 32px;">Accéder à mon espace client</a></td></tr></table>

<p class="em-p" style="margin:0;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:12px;color:#9CA3AF;">IP de signature : {{ $ip_signature ?? '—' }} · Horodatage : {{ $horodatage_signature ?? '—' }}</p>
@endsection
