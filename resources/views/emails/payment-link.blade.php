@component('emails.layout', ['title' => 'Votre lien de paiement — FEDPAWA'])
    @slot('header')
    <h1 class="em-h1">Votre lien de paiement</h1>
    @endslot

    <p>Bonjour {{ $client_nom }},</p>

    <p>Votre dossier de domiciliation (<strong>{{ $dossier_id }}</strong>) est prêt pour paiement.</p>

    <p>
        <strong>Montant :</strong> {{ $montant }}<br>
        <strong>Lien valable jusqu'au :</strong> {{ $expires_at }} (24 heures)
    </p>

    <div style="text-align: center; margin: 30px 0;">
        <a href="{{ $payment_link }}" style="background: #15294D; color: #fff; padding: 15px 30px; text-decoration: none; border-radius: 5px; font-weight: bold; display: inline-block;">
            Accéder au paiement
        </a>
    </div>

    <p>Ou copiez ce lien dans votre navigateur :</p>
    <p style="word-break: break-all; color: #666;">{{ $payment_link }}</p>

    <p>Ce lien est utilisable plusieurs fois jusqu'à son expiration.</p>

    <p>Cordialement,<br>L'équipe FEDPAWA</p>
@endcomponent
