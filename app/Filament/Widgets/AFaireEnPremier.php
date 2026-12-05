<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Cas\CasResource;
use App\Filament\Resources\Cas\Tables\CasTable;
use App\Models\Cas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sous les cinq compteurs : les dossiers qui ne peuvent pas attendre, et pourquoi.
 *
 * Les files disent combien ; cette liste dit par quoi commencer. Elle ne crée
 * pas une sixième vue — chaque ligne appartient à l'une des cinq et y renvoie.
 * Y entrent : un ticket que Lift va fermer, une demande de Lift restée sans
 * réponse, une réponse de Lift pas encore lue, un dossier marqué urgent
 * (voir Cas::priorite, qui est la règle, et son pendant SQL scopePrioritaires).
 *
 * Vide, elle le dit : c'est une information aussi.
 */
class AFaireEnPremier extends TableWidget
{
    protected static ?int $sort = -2;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('À faire en premier')
            ->query(fn (): Builder => Cas::query()->prioritaires()->parPriorite())
            ->paginated([10, 25])
            ->defaultPaginationPageOption(10)
            ->columns([
                // Trois colonnes, pas cinq : la liste doit tenir sur un portable,
                // volet ouvert, sans défilement horizontal — sinon le bouton de
                // droite sort de l'écran et la phrase s'écrit un mot par ligne.
                TextColumn::make('pourquoi')
                    ->label('Pourquoi maintenant')
                    ->state(fn (Cas $record): ?string => $record->priorite()['raison'] ?? null)
                    ->badge()
                    ->color(fn (Cas $record): string => $record->priorite()['couleur'] ?? 'gray'),
                // La phrase de la fiche, telle quelle : une seule formulation de
                // « quoi faire », où qu'on la lise. Dessous, de quel dossier il s'agit.
                TextColumn::make('quoi')
                    ->label('Quoi faire')
                    ->state(fn (Cas $record): string => $record->prochaineAction())
                    ->weight('medium')
                    ->description(fn (Cas $record): string => $record->reference.' · '.str($record->sujet())->limit(70))
                    ->wrap()
                    // Sans plancher, un tableau trop serré la réduit à son mot le plus long.
                    ->extraCellAttributes(['style' => 'min-width: 16rem']),
                TextColumn::make('ticket_lift')
                    ->label('Ticket Lift')
                    ->formatStateUsing(fn (?string $state): string => "#{$state}")
                    ->url(fn (Cas $record): ?string => $record->lienPortailZendesk())
                    ->openUrlInNewTab()
                    ->color('primary')
                    ->placeholder('—'),
            ])
            ->recordActions([
                CasTable::reponseTraitee(),
                CasTable::clore(),
            ])
            ->recordUrl(fn (Cas $record): string => CasResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading('Rien ne presse')
            ->emptyStateDescription('Aucune réponse de Lift en attente, aucun dossier urgent.');
    }
}
