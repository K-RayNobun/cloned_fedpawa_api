<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * E-mail transactionnel du catalogue (BRIEF-B3 / CATALOGUE-EVENEMENTS.md) :
 * un gabarit Blade resources/views/emails/<NN>-<slug>.blade.php + un sujet
 * français par événement. Le rendu part via le mailer par défaut
 * (MAIL_MAILER=log en test → laravel.log ; resend le jour J).
 */
class EventMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $evenement,
        public string $sujet,
        public string $vue,
        public array $donnees = [],
    ) {}

    public function build(): static
    {
        $mail = $this->subject($this->sujet)->view($this->vue, $this->donnees);

        // Pièce jointe PDF optionnelle (ex : contrat signé joint à l'e-mail
        // de confirmation). Clés attendues dans $donnees :
        //   'attach_pdf'      => contenu binaire du PDF,
        //   'attach_filename' => nom de fichier proposé au téléchargement.
        if (! empty($this->donnees['attach_pdf'])) {
            $mail->attachData(
                $this->donnees['attach_pdf'],
                $this->donnees['attach_filename'] ?? 'document.pdf',
                ['mime' => 'application/pdf'],
            );
        }

        // Pièces jointes des mails admin (mandat 2026-12-31, bug « les
        // fichiers joints n'arrivent pas chez le destinataire ») : elles
        // étaient enregistrées en base mais jamais transmises au mailer.
        // Clé attendue dans $donnees :
        //   'pieces_jointes' => ['/storage/mail-attachments/pj_….pdf', …]
        //   (chaque entrée peut aussi être ['url' => …, 'nom' => …]).
        foreach ((array) ($this->donnees['pieces_jointes'] ?? []) as $pj) {
            $url = is_array($pj) ? ($pj['url'] ?? null) : $pj;
            $nom = is_array($pj) ? ($pj['nom'] ?? null) : null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            try {
                // 1) Fichier du disque « public » local : /storage/<chemin>
                //    → chemin réel (fonctionne même sans storage:link).
                $relatif = null;
                $prefixe = rtrim(Storage::disk('public')->url(''), '/');
                if ($prefixe !== '' && str_starts_with($url, $prefixe.'/')) {
                    $relatif = ltrim(substr($url, strlen($prefixe)), '/');
                } elseif (str_starts_with($url, '/storage/')) {
                    $relatif = ltrim(substr($url, strlen('/storage')), '/');
                }
                if ($relatif !== null && Storage::disk('public')->exists($relatif)) {
                    $mail->attachFromPath(
                        Storage::disk('public')->path($relatif),
                        $nom ?? self::nomLisible($relatif),
                    );
                    continue;
                }

                // 2) URL absolue (CDN / autre domaine) : contenu téléchargé
                //    puis joint en pièce.
                if (preg_match('#^https?://#i', $url)) {
                    $reponse = Http::timeout(15)->get($url);
                    if ($reponse->successful()) {
                        $mail->attachData(
                            $reponse->body(),
                            $nom ?? self::nomLisible(parse_url($url, PHP_URL_PATH) ?? 'piece-jointe'),
                        );
                    }
                    continue;
                }
            } catch (\Throwable $e) {
                // Une pièce jointe indisponible ne doit pas bloquer l'envoi.
                Log::warning('EventMail : pièce jointe ignorée — '.$e->getMessage());
            }
        }

        return $mail;
    }

    /** Nom de fichier présentable : retire le préfixe de stockage
     * pj_<uniqid>_<original> posé par uploadPieceJointe(). */
    public static function nomLisible(string $cheminOuNom): string
    {
        $base = basename($cheminOuNom);
        if (preg_match('/^pj_[0-9a-f]{8,}\.[0-9]+_(.+)$/', $base, $m)) {
            return $m[1];
        }

        return $base;
    }
}
