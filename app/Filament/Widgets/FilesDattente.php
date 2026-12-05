<?php

namespace App\Filament\Widgets;

use App\Enums\EtatLift;
use App\Enums\VueDossier;
use App\Filament\Resources\Cas\CasResource;
use App\Models\Cas;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * L'accueil : les cinq files, leur compteur, et un clic pour y aller.
 *
 * Mêmes vues, même découpage, même code (VueDossier) que les onglets de la liste
 * — il ne peut donc pas y avoir deux vérités sur le nombre de dossiers qui
 * attendent.
 *
 * Sous chaque compteur, ce qui presse dans la file quand quelque chose presse
 * (« 3 réponses à lire »), sinon le geste qu'on y fait. Un compteur seul dit
 * combien ; il ne dit pas si c'est grave.
 */
class FilesDattente extends StatsOverviewWidget
{
    protected static ?int $sort = -3;

    protected ?string $heading = 'Ce qui vous attend';

    protected function getStats(): array
    {
        return array_map(
            fn (VueDossier $vue): Stat => Stat::make(
                $vue->getLabel(),
                $vue->filtrer(Cas::query())->count(),
            )
                ->description($this->fait($vue) ?? $vue->resume())
                ->color($vue->getColor())
                // Le paramètre s'appelle `tab`, et pas `activeTab` : c'est le nom
                // que Filament expose dans l'URL (#[Url(as: 'tab')] sur ListRecords).
                // Se tromper ici ne casse rien bruyamment — la page s'ouvre, mais
                // toujours sur l'onglet par défaut. D'où le test qui suit ce lien.
                ->url(CasResource::getUrl('index', ['tab' => $vue->value])),
            VueDossier::cases(),
        );
    }

    /** Ce qui presse dans cette file, ou null si rien ne presse. */
    private function fait(VueDossier $vue): ?string
    {
        $file = fn () => $vue->filtrer(Cas::query());

        $faits = match ($vue) {
            VueDossier::AComplete => [
                $this->compte($file()->whereNull('relance_client_le')->whereNotNull('client_email'), 'jamais relancé', 'jamais relancés'),
                $this->compte($file()->whereNull('categorie'), 'à classer', 'à classer'),
            ],
            VueDossier::ChezLift => [
                $this->compte($file()->where('statut_lift', EtatLift::ClotureImminente->value), 'ticket fermé sous 24 h', 'tickets fermés sous 24 h'),
                $this->compte($file()->whereNotNull('reponse_lift_le'), 'réponse à lire', 'réponses à lire'),
                $this->compte($file()->whereIn('statut_lift', [EtatLift::Resolu->value, EtatLift::Ferme->value]), 'terminé chez Lift, à clore', 'terminés chez Lift, à clore'),
            ],
            default => [],
        };

        $faits = array_filter($faits);

        return $faits === [] ? null : implode(' · ', $faits);
    }

    private function compte($query, string $singulier, string $pluriel): ?string
    {
        $nombre = $query->count();

        return $nombre === 0 ? null : $nombre.' '.($nombre === 1 ? $singulier : $pluriel);
    }
}
