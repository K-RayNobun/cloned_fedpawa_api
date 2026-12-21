{{-- Code de réinitialisation de mot de passe — gabarit du catalogue FEDPAWA
     (remplace l'ancien envoi en texte brut de NotificationService::sendOtp). --}}
@extends('emails.layout')

@section('titre_page')
Votre code de réinitialisation — FEDPAWA
@endsection

@section('preheader')
Votre code de réinitialisation est {{ $code }}. Il expire dans 15 minutes.
@endsection

@section('content')

<div class="em-kicker" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:#15294D;margin-bottom:14px;">Sécurité du compte</div>
<h1 class="em-h1" style="margin:0 0 20px;font-family:'Playfair Display',Georgia,'Times New Roman',serif;font-size:26px;font-weight:700;line-height:1.25;color:#0A1424;">Votre code de réinitialisation</h1>

<p class="em-p" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:15px;line-height:1.7;color:#1E293B;">Bonjour@if(!empty($client_nom)) <strong>{{ $client_nom }}</strong>@endif,<br>vous avez demandé la réinitialisation de votre mot de passe. Utilisez le code ci-dessous pour poursuivre :</p>

<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
    <tr>
        <td class="em-box" style="background-color:#F7F5F0;border:1px solid #E2DDD5;border-radius:8px;padding:20px 18px;text-align:center;">
            <div class="em-box-label" style="font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:11px;font-weight:700;letter-spacing:0.16em;text-transform:uppercase;color:#5A6478;margin-bottom:8px;">Code de vérification</div>
            <div class="em-box-val" style="font-family:'Courier New',Courier,monospace;font-size:30px;font-weight:700;letter-spacing:10px;color:#15294D;">{{ $code }}</div>
        </td>
    </tr>
</table>

<p class="em-muted" style="margin:0 0 16px;font-family:'Open Sans','Helvetica Neue',Arial,sans-serif;font-size:13px;line-height:1.65;color:#5A6478;">Ce code expire dans <strong>{{ $validite ?? '15 minutes' }}</strong>. Si vous n'êtes pas à l'origine de cette demande, ignorez cet e-mail : votre mot de passe restera inchangé.</p>
@endsection
