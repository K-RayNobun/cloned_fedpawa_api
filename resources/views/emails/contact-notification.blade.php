{{-- Notification interne : nouveau message de contact (formulaire public) —
     remplace l'ancien envoi en texte brut de NotificationService::sendContactNotification. --}}
@extends('emails.layout')

@section('titre_page')
Nouveau message de contact — FEDPAWA
@endsection

@section('preheader')
Nouveau message de {{ $nom }} ({{ $email }}) — sujet : {{ $sujet }}.
@endsection

@section('content')

<div class="em-kicker" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:#15294D;margin-bottom:14px;">Boîte de réception — Contact</div>
<h1 class="em-h1" style="margin:0 0 20px;font-family:'Playfair Display',Georgia,'Times New Roman',serif;font-size:26px;font-weight:700;line-height:1.25;color:#0A1424;">Nouveau message de contact — {{ $sujet }}</h1>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 20px;">
    <tr>
        <td class="em-box" style="background-color:#F7F5F0;border:1px solid #E2DDD5;border-radius:8px;padding:16px 18px;">
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin-bottom:4px;">Nom</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $nom }}</div>
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">E-mail</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $email }}</div>
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin:12px 0 4px;">Téléphone</div>
            <div class="em-box-val" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:14px;font-weight:600;color:#1E293B;">{{ $telephone ?: '—' }}</div>
        </td>
    </tr>
</table>

<div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin-bottom:8px;">Message</div>
<p class="em-p" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:1.7;color:#1E293B;white-space:pre-line;">{{ $message }}</p>

<p class="em-muted" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;line-height:1.65;color:#5A6478;">Reçu le {{ $date_reception ?? now()->format('d/m/Y à H:i') }}. Répondez directement à l'adresse ci-dessus pour contacter l'expéditeur.</p>
@endsection
