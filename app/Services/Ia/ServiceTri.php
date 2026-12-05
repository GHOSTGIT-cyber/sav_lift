<?php

namespace App\Services\Ia;

use App\Models\Cas;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Point d'entrée du tri IA, partagé par la relève (un dossier s'ouvre) et la
 * commande `sav:trier` (reprise de l'existant).
 *
 * Le tri **propose** : il écrit `categorie`, que l'humain corrige d'un clic, et
 * ne touche jamais à un champ déjà renseigné. Comme l'extraction, il est non
 * bloquant (un appel raté laisse le dossier « à classer ») et désactivable
 * (sans clé IA, on ne fait rien).
 */
class ServiceTri
{
    public function __construct(private readonly TrieurDossier $trieur) {}

    public function estConfigure(): bool
    {
        return $this->trieur->estConfigure();
    }

    /**
     * Trie le dossier et applique le résultat.
     *
     * @return array<string, mixed>|null Ce que le modèle a compris, ou null si le tri n'a pas eu lieu.
     */
    public function pourCas(Cas $cas): ?array
    {
        if (! $this->estConfigure()) {
            return null;
        }

        try {
            $tri = $this->trieur->trier($cas);
        } catch (Throwable $e) {
            Log::warning('Tri IA échoué', ['cas' => $cas->reference, 'erreur' => $e->getMessage()]);

            return null;
        }

        $this->appliquer($cas, $tri);

        return $tri;
    }

    /**
     * Écrit le résultat — sans jamais écraser ce qu'un humain a déjà posé.
     *
     * @param  array<string, mixed>  $tri
     * @return bool true si un client a été identifié au passage.
     */
    public function appliquer(Cas $cas, array $tri): bool
    {
        $clientTrouve = false;

        if ($tri['categorie'] !== null) {
            $cas->categorie = $tri['categorie'];
        }

        if (blank($cas->client_email) && $tri['client_email'] !== null) {
            $cas->client_email = $tri['client_email'];
            $clientTrouve = true;
        }

        $cas->client_nom ??= $tri['client_nom'];
        $cas->produit ??= $tri['produit'];
        $cas->modele ??= $tri['modele'];
        $cas->numero_serie ??= $tri['mhs'];
        $cas->sales_order ??= $tri['sales_order'];
        $cas->urgent = $cas->urgent || $tri['urgent'];

        $cas->save();

        return $clientTrouve;
    }
}
