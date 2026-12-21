<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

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

        return $mail;
    }
}
