<?php

namespace App\Jobs;

use App\Models\ContractDraft;
use App\Services\SimulationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Job des événements simulés de recette (SimulationService).
 *
 * - event 'paiement'  : événement « paiement détecté » programmé +45 s
 *   après une initiation Campay avec numéro de test.
 * - event 'signature' : événement « réussite signature manuelle »
 *   programmé +30 s après le "prêt à 100 %".
 *
 * Idempotent : SimulationService re-valide les gardes (statut + horodatage)
 * à l'exécution. Si le worker est inactif, le filet de sécurité polling
 * (getDraft / paymentStatus) exécute le même service au premier passage
 * après l'échéance.
 */
class SimulationEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public int $draftId,
        public string $event,
    ) {}

    public function handle(SimulationService $simulation): void
    {
        $draft = ContractDraft::find($this->draftId);
        if (! $draft) {
            return;
        }

        if ($this->event === 'paiement') {
            $simulation->confirmationPaiementSiDue($draft);
        } elseif ($this->event === 'signature') {
            $simulation->reussiteSignatureSiDue($draft);
        }
    }
}
