<?php

namespace App\Services;

use App\Mail\EventMail;
use App\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Parité de src/Service/NotificationService.php : SMTP non configuré
 * => pas d'envoi (dégradation gracieuse, parité isConfigured()).
 * En Laravel : MAIL_MAILER smtp + host réel requis, sinon log silencieux.
 *
 * Push PWA : sendRenewalReminder crée aussi l'événement in-app
 * (type abonnement « Renouvellement proche ») — ancrage du cron legacy.
 *
 * Catalogue d'e-mails événementiels (BRIEF-B3) : chaque événement important
 * dispose d'un gabarit Blade sous resources/views/emails/. La méthode
 * sendEventEmail() rend le gabarit et l'envoie au client si son adresse
 * e-mail est vérifiée (gate CONTRAT-VERIF.md).
 *
 * 2026-12-21 — fin des envois « texte brut » : toutes les méthodes qui
 * construisaient un corps HTML à la main (sendOtp, sendWelcomeEmail,
 * sendVerificationEmail, sendRenewalReminder, sendContactNotification)
 * passent désormais par les gabarits chartés du catalogue
 * (emails.01-…, 02-…, 12-…, 14-…, otp-reinitialisation, contact-notification).
 */
class NotificationService
{
    public function __construct(private PushService $push) {}

    /**
     * Envoie un e-mail événementiel depuis un gabarit Blade du catalogue.
     *
     * @param  array<string, mixed>  $donnees  Variables passées à la vue Blade
     *                                         (ex: ['$client_nom' => '...', ...])
     */
    public function sendEventEmail(Client $client, string $evenement, string $sujet, string $vue, array $donnees = []): bool
    {
        // Gate CONTRAT-VERIF.md : aucun e-mail de notification à un client
        // non vérifié (sauf les e-mails transactionnels d'auth gérés ailleurs).
        if (! $client->estVerifie()) {
            \Log::info("NotificationService: e-mail {$evenement} ignoré (e-mail non vérifié) client {$client->id}");

            return false;
        }

        if (! $this->isConfigured()) {
            \Log::info("NotificationService: SMTP non configuré — e-mail {$evenement} non envoyé à {$client->email}");

            return false;
        }

        try {
            Mail::to($client->email)->send(new EventMail($evenement, $sujet, $vue, $donnees));

            return true;
        } catch (\Throwable $e) {
            \Log::warning("NotificationService: échec envoi e-mail {$evenement} à {$client->email} : ".$e->getMessage());

            return false;
        }
    }

    /**
     * Le transport e-mail est-il réellement configuré (SMTP avec un hôte
     * réel) ? Appelé par les appelants pour DIRE explicitement quand un
     * envoi n'est pas possible, au lieu de faire croire à un envoi.
     */
    public function transportConfigure(): bool
    {
        return $this->isConfigured();
    }

    private function isConfigured(): bool
    {
        $mailer = (string) config('mail.default', '');
        // Laravel 11+ : l'hôte vit dans mail.mailers.smtp.host (pas mail.host)
        $host = (string) (config('mail.mailers.smtp.host') ?? config('mail.host', ''));
        $port = (int) (config('mail.mailers.smtp.port') ?? 0);

        return $mailer === 'resend'
            || ($mailer === 'smtp' && $host !== '' && $port > 0)
            && ! str_contains($host, 'example.com')
            && ! str_contains($host, 'localhost');
    }

    /**
     * Envoi d'un e-mail depuis un GABARIT Blade du catalogue — même chemin
     * que sendEventEmail mais sans exiger d'entité Client (certains envois
     * ciblent une adresse libre : contact admin, adresse de paiement…).
     * Remplace les anciens corps HTML écrits à la main (texte nu sans
     * mise en page).
     */
    private function sendFromTemplate(string $email, string $evenement, string $sujet, string $vue, array $donnees = []): bool
    {
        if (! $this->isConfigured()) {
            \Log::info("NotificationService: SMTP non configuré — e-mail {$evenement} non envoyé à {$email}");

            return false;
        }
        try {
            Mail::to($email)->send(new EventMail($evenement, $sujet, $vue, $donnees));

            return true;
        } catch (\Throwable $e) {
            \Log::warning("NotificationService: échec envoi e-mail {$evenement} à {$email} : ".$e->getMessage());

            return false;
        }
    }

    public function sendRenewalReminder(string $email, string $clientName): bool
    {
        // Push PWA : ancrage cron legacy — événement in-app type abonnement.
        // Best-effort : e-mail sans client connu ne crée rien.
        $client = DB::table('clients')->where('email', $email)->first();
        $pack = null;
        $montant = null;
        $dateRenouvellement = null;
        if ($client) {
            $abonnement = DB::table('abonnements')
                ->where('client_id', $client->id)
                ->orderByDesc('date_debut')
                ->first();
            if ($abonnement) {
                $pack = $abonnement->pack;
                $montant = $abonnement->prix !== null
                    ? number_format((float) $abonnement->prix, 0, ',', ' ').' FCFA'
                    : null;
                $dateRenouvellement = $abonnement->date_fin
                    ? \Carbon\Carbon::parse($abonnement->date_fin)->format('d/m/Y')
                    : null;
            }
            $this->push->sendToClient(
                (int) $client->id,
                'abonnement',
                'Renouvellement proche',
                'Bonjour '.htmlspecialchars($clientName).', votre abonnement expire bientôt. Pensez à le renouveler.',
                '/espace-client?tab=abonnements'
            );
        }

        return $this->sendFromTemplate(
            $email,
            'abonnement_renouvellement',
            'Rappel : votre abonnement arrive à échéance — FEDPAWA',
            'emails.14-abonnement-renouvellement',
            [
                'client_nom' => $clientName,
                'pack' => $pack ?? 'votre abonnement',
                'montant' => $montant,
                'devise' => 'FCFA',
                'date_renouvellement' => $dateRenouvellement ?? now()->addDays(7)->format('d/m/Y'),
                'lien_action' => config('app.url', 'https://www.fedpawa.com').'/espace-client?tab=abonnements',
            ]
        );
    }

    public function sendWelcomeEmail(string $email, string $clientName): bool
    {
        return $this->sendFromTemplate(
            $email,
            'inscription_bienvenue',
            'Bienvenue chez FEDPAWA',
            'emails.02-inscription-bienvenue',
            [
                'client_nom' => $clientName,
                'client_email' => $email,
                'lien_espace_client' => config('app.url', 'https://www.fedpawa.com').'/espace-client',
            ]
        );
    }

    /**
     * E-mail de vérification d'adresse (CONTRAT-VERIF.md).
     *
     * Envoi via le mailer PAR DÉFAUT (Mail::send) et non via
     * sendFromTemplate()/isConfigured() : ainsi le même code fonctionne avec
     * MAIL_MAILER=log (test : l'e-mail complet, lien compris, atterrit dans
     * storage/logs/laravel.log) et avec MAIL_MAILER=smtp (prod : Brevo,
     * activé par l'orchestrateur SANS changement de code).
     * Gabarit charté 01-verification-email (fini le corps HTML à la main).
     *
     * @param  string  $url  URL complète du contrat : https://www.fedpawa.com/verification-email?token=<token>
     */
    public function sendVerificationEmail(Client $client, string $url): bool
    {
        try {
            Mail::to($client->email)->send(new EventMail(
                'verification_email',
                'Vérifiez votre adresse e-mail — FEDPAWA',
                'emails.01-verification-email',
                [
                    'client_nom' => (string) $client->nom,
                    'client_email' => $client->email,
                    'duree_validite' => Client::VERIFICATION_TTL_HEURES.' heures',
                    'lien_verification' => $url,
                ]
            ));

            return true;
        } catch (\Throwable $e) {
            \Log::warning("sendVerificationEmail échec pour {$client->email} : ".$e->getMessage());

            return false;
        }
    }

    public function sendOtp(string $email, string $code): bool
    {
        return $this->sendFromTemplate(
            $email,
            'otp_reinitialisation',
            'Votre code de réinitialisation FEDPAWA',
            'emails.otp-reinitialisation',
            [
                'code' => $code,
                'validite' => '15 minutes',
            ]
        );
    }

    /**
     * Parité src/Service/NotificationService.php::sendContactNotification :
     * mail admin « Nouveau message de contact — <sujet> » avec nom, e-mail,
     * téléphone et corps du message, rendu via le gabarit charté
     * emails.contact-notification (fini le corps texte brut).
     */
    public function sendContactNotification(string $dest, string $sujet, string $nom, string $email, string $telephone, string $message): bool
    {
        return $this->sendFromTemplate(
            $dest,
            'contact_notification',
            'Nouveau message de contact — '.$sujet,
            'emails.contact-notification',
            [
                'sujet' => $sujet,
                'nom' => $nom,
                'email' => $email,
                'telephone' => $telephone,
                'message' => $message,
                'date_reception' => now()->format('d/m/Y à H:i'),
            ]
        );
    }

    /** Envoi du lien de paiement par e-mail (étape 2 du flux de souscription) */
    public function sendPaymentLinkEmail(string $email, array $data): bool
    {
        if (! $this->isConfigured()) {
            \Log::info("NotificationService: SMTP non configuré — e-mail de lien de paiement non envoyé à {$email}");

            return false;
        }

        try {
            Mail::to($email)->send(new EventMail('payment_link', $data['sujet'] ?? 'Votre lien de paiement — FEDPAWA', $data['vue'] ?? 'emails.payment-link', $data));

            return true;
        } catch (\Throwable $e) {
            \Log::warning("NotificationService: échec envoi e-mail de lien de paiement à {$email} : ".$e->getMessage());

            return false;
        }
    }
}
