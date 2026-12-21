{{-- Contrat signé + paiement confirmé — e-mail final de souscription.
     Anciennement référencé comme « emails.14-contrat-signe-paiement » mais
     JAMAIS créé : l'e-mail de succès n'était donc jamais rendu (vue inexistante
     => exception silencieuse). Mandat 2026-12-21 : le voilà, avec le contrat
     signé en pièce jointe (EventMail::attachData). --}}
@extends('emails.layout')

@section('titre_page')
Votre contrat signé — FEDPAWA
@endsection

@section('preheader')
Votre contrat de domiciliation est signé et votre paiement confirmé. Le contrat signé est joint à cet e-mail.
@endsection

@section('content')

<div class="em-kicker" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:#15294D;margin-bottom:14px;">Souscription finalisée</div>
<h1 class="em-h1" style="margin:0 0 20px;font-family:'Playfair Display',Georgia,'Times New Roman',serif;font-size:26px;font-weight:700;line-height:1.25;color:#0A1424;">Félicitations {{ $client_nom ?? '' }}, votre contrat est signé</h1>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
    <tr>
        <td class="em-banner-ok" style="background-color:#EAF5EF;border-left:4px solid #1E7D4F;border-radius:8px;padding:14px 18px;">
            <div class="em-banner-ok-t" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;font-weight:700;color:#1E7D4F;margin-bottom:4px;">Paiement confirmé et signature scellée</div>
            <div class="em-banner-ok-p" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;line-height:1.6;color:#1E293B;">Votre souscription est finalisée. Votre service est activé et votre espace client est débloqué.</div>
        </td>
    </tr>
</table>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px;">
    <tr>
        <td class="em-box" style="background-color:#F7F5F0;border:1px solid #E2DDD5;border-radius:8px;padding:16px 18px;">
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin-bottom:4px;">Dossier</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">#{{ $dossier_id ?? '—' }}</div>
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">Pack souscrit</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $pack ?? '—' }}</div>
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">Montant réglé</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $montant_paye ?? '—' }}</div>
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">Horodatage de la signature</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $horodatage_signature ?? '—' }}</div>
            @if(!empty($transaction_id))
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">Référence de transaction</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $transaction_id }}</div>
            @endif
        </td>
    </tr>
</table>

<p class="em-p" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:1.7;color:#1E293B;">Votre <strong>contrat signé est joint à cet e-mail</strong> (PDF). Vous pouvez également le retélécharger à tout moment depuis votre espace client, onglet « Mes contrats ».</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:8px 0 24px;">
    <tr>
        <td align="center" bgcolor="#15294D" class="em-cta-td" style="background-color:#15294D;">
            <!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="{{ $lien_espace_client ?? '#' }}" style="height:50px;v-text-anchor:middle;width:300px;" arcsize="0%" fillcolor="#15294D" stroke="f"><v:textbox inset="0,0,0,0"><center style="color:#FFFFFF;font-family:Arial,sans-serif;font-size:13px;font-weight:700;letter-spacing:2px;text-transform:uppercase;">Accéder à mon espace client</center></v:textbox></v:roundrect><![endif]--><!--[if !mso]><!-->
            <a href="{{ $lien_espace_client ?? '#' }}" class="em-btn" style="display:inline-block;background-color:#15294D;color:#FFFFFF;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;font-weight:700;letter-spacing:2px;text-transform:uppercase;text-decoration:none;padding:16px 32px;">Accéder à mon espace client</a>
            <!--<![endif]-->
        </td>
    </tr>
</table>

@if(!empty($hash_sha256))
<p class="em-muted" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:12px;line-height:1.65;color:#5A6478;">Empreinte SHA-256 du contrat signé : <span style="overflow-wrap:anywhere;word-break:break-all;font-family:'Courier New',Courier,monospace;">{{ $hash_sha256 }}</span></p>
@endif

<p class="em-muted" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;line-height:1.65;color:#5A6478;">Cordialement,<br>L'équipe FEDPAWA Corporate Solutions</p>
@endsection
