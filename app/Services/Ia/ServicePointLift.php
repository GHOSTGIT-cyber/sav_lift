<?php

namespace App\Services\Ia;

use App\Models\Cas;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Point d'entrée du « point Lift », partagé par la relève, le rattrapage
 * (`sav:suivi-lift --ia`) et le bouton de la fiche.
 *
 * Mêmes garanties que ServiceExtraction : **non bloquant** (un appel raté ne
 * coûte ni le mail ni le dossier — le point précédent reste affiché) et
 * **désactivable** (sans clé IA, on ne fait rien).
 */
class ServicePointLift
{
    public function __construct(private readonly AnalysteLift $analyste) {}

    public function estConfigure(): bool
    {
        return $this->analyste->estConfigure();
    }

    /** @return bool true si le point a été (re)fait. */
    public function pourCas(Cas $cas): bool
    {
        if (! $this->estConfigure() || blank($cas->ticket_lift)) {
            return false;
        }

        try {
            $point = $this->analyste->analyser($cas);
        } catch (Throwable $e) {
            Log::warning('Point Lift échoué', ['cas' => $cas->reference, 'erreur' => $e->getMessage()]);

            return false;
        }

        $cas->forceFill([
            'point_lift' => $point['point'],
            // Remplacé à chaque point, null compris : une demande à laquelle on a
            // répondu doit disparaître de l'écran.
            'lift_attend' => $point['attend'],
            'point_lift_le' => now(),
            // Le suivi d'un colis, lui, ne s'écrase pas : une saisie humaine prime.
            'tracking' => $cas->tracking ?: $point['tracking'],
        ])->save();

        return true;
    }
}
