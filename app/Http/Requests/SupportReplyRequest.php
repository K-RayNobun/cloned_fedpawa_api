<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Réponse d'un client dans le fil d'un de ses tickets support
 * (POST /api/v1/support/reply — mandat 2026-12-31) :
 * - ticket_id requis (le ticket doit appartenir au client : garde contrôleur) ;
 * - content requis, 5000 max (parité SupportStoreRequest) ;
 * - in_reply_to_id optionnel : identifiant du message du fil auquel le
 *   client répond (null = réponse au message initial du ticket).
 */
class SupportReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // garde d'auth gérée par le middleware auth:sanctum
    }

    public function rules(): array
    {
        return [
            'ticket_id' => ['required', 'integer', 'min:1'],
            'content' => ['required', 'string', 'max:5000'],
            'in_reply_to_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'ticket_id.required' => 'Champs requis',
            'content.required' => 'Champs requis',
            'content.max' => 'Réponse trop longue (max 5000)',
            'in_reply_to_id.*' => 'Message de référence invalide',
        ];
    }
}
