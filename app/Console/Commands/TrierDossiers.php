<?php

namespace App\Console\Commands;

use App\Models\Cas;
use App\Services\Ia\ExtractionException;
use App\Services\Ia\TrieurDossier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Trie les dossiers par l'IA : nature de la demande, vrai client, matériel.
 *
 * Le tri **propose** — il ne fait qu'écrire `categorie`, que l'humain corrige
 * d'un clic depuis la liste. Et il ne touche jamais à un champ déjà renseigné :
 * une saisie humaine prime toujours.
 */
class TrierDossiers extends Command
{
    protected $signature = 'sav:trier
                            {--limite= : Nombre maximum de dossiers traités (borne le quota IA)}
                            {--tout : Reprendre aussi les dossiers déjà classés}
                            {--simuler : Afficher ce qui serait écrit, sans rien enregistrer}';

    protected $description = 'Classe les dossiers SAV par IA : garantie Lift / atelier / commercial / hors SAV.';

    public function handle(TrieurDossier $trieur): int
    {
        if (! $trieur->estConfigure()) {
            $this->components->error('Aucune clé IA configurée (SAV_IA_CLE) : tri impossible.');

            return self::FAILURE;
        }

        $dossiers = Cas::query()
            ->when(! $this->option('tout'), fn ($q) => $q->whereNull('categorie'))
            ->with(['messages', 'pieceJointes'])
            ->orderBy('id')
            ->when($this->option('limite'), fn ($q) => $q->limit(max(1, (int) $this->option('limite'))))
            ->get();

        if ($dossiers->isEmpty()) {
            $this->components->info('Aucun dossier à trier.');

            return self::SUCCESS;
        }

        $simule = (bool) $this->option('simuler');

        $this->components->info(sprintf(
            '%d dossier(s) à trier%s.',
            $dossiers->count(),
            $simule ? ' — SIMULATION, rien ne sera enregistré' : '',
        ));

        $compteurs = ['classés' => 0, 'trop incertains' => 0, 'en erreur' => 0, 'clients retrouvés' => 0];

        foreach ($dossiers as $cas) {
            try {
                $tri = $trieur->trier($cas);
            } catch (ExtractionException|Throwable $e) {
                $compteurs['en erreur']++;
                $this->components->warn("{$cas->reference} : {$e->getMessage()}");
                Log::warning('Tri IA échoué', ['cas' => $cas->reference, 'erreur' => $e->getMessage()]);

                continue;
            }

            $this->afficher($cas, $tri);

            if ($tri['categorie'] === null) {
                $compteurs['trop incertains']++;
            } else {
                $compteurs['classés']++;
            }

            if (! $simule && $this->appliquer($cas, $tri)) {
                $compteurs['clients retrouvés']++;
            }
        }

        $this->newLine();

        foreach ($compteurs as $libelle => $nombre) {
            if ($nombre > 0) {
                $this->components->twoColumnDetail($libelle, (string) $nombre);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Écrit le résultat — sans jamais écraser ce qu'un humain a déjà posé.
     *
     * @param  array<string, mixed>  $tri
     * @return bool true si un client a été identifié au passage.
     */
    private function appliquer(Cas $cas, array $tri): bool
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

    /** @param  array<string, mixed>  $tri */
    private function afficher(Cas $cas, array $tri): void
    {
        $categorie = $tri['categorie']?->getLabel() ?? 'NON CLASSÉ (confiance trop faible)';

        $this->components->twoColumnDetail(
            "<fg=cyan>{$cas->reference}</> {$categorie}",
            sprintf('confiance %.0f%%', $tri['confiance'] * 100),
        );

        $this->line("     <fg=gray>{$tri['motif']}</>");

        if ($tri['resume'] !== '') {
            $this->line('     <fg=gray>'.Str::limit($tri['resume'], 100).'</>');
        }

        if (blank($cas->client_email) && $tri['client_email'] !== null) {
            $this->line("     <fg=green>client retrouvé : {$tri['client_email']}</>");
        }
    }
}
