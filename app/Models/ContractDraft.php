<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContractDraft extends Model
{
    protected $table = 'contract_drafts';
    public $timestamps = true;

    protected $fillable = [
        'client_id', 'signer_email', 'payer_email', 'flow_token',
        'statut', 'current_step', 'pack', 'prix', 'contrat_data', 'hash_brouillon',
        'hash_sha256', 'signed_pdf_path', 'ip_address', 'user_agent',
        'session_id', 'paiement_transaction_id', 'otp_verified_at',
        'restoration_token', 'restoration_expires_at',
        'payment_email', 'payment_token', 'payment_expires_at',
        // Paiement bancaire en ligne Tranzak (request/details — PaiementTranzakController)
        'tranzak_request_id', 'tranzak_mch_ref', 'tranzak_status',
        // Événements simulés de recette (SimulationService) : sans ces clés,
        // la programmation des délais 45 s / 30 s était silencieusement
        // ignorée (mass assignment).
        'simulation_payment_at', 'simulation_signature_at',
    ];

    protected $casts = [
        'prix' => 'float',
        'contrat_data' => 'array',
        'otp_verified_at' => 'datetime',
        'restoration_expires_at' => 'datetime',
        'payment_expires_at' => 'datetime',
        'simulation_payment_at' => 'datetime',
        'simulation_signature_at' => 'datetime',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
