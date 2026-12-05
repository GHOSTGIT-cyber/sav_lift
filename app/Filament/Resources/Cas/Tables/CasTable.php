<?php

namespace App\Filament\Resources\Cas\Tables;

use App\Enums\CategorieDossier;
use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Enums\VueDossier;
use App\Filament\Resources\Cas\CasResource;
use App\Models\Cas;
use App\Services\Dossier\RegleCompletude;
use App\Services\Ia\ExtractionException;
use App\Services\Ia\RedacteurLift;
use App\Support\Partenaires;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Component;

class CasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // L'ordre de travail, pas l'ordre d'arrivée : ce qui est urgent, puis
            // ce que Lift attend qu'on lise, puis le fil le plus récemment actif.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByDesc('urgent')
                ->orderByRaw('case when reponse_lift_le is null then 1 else 0 end')
                ->orderByRaw('coalesce((select max(received_at) from messages where messages.cas_id = cas.id), cas.created_at) desc')
                // À activité égale, le dernier ouvert d'abord — et un ordre stable.
                ->orderByDesc('cas.id'))
            // « Ce qui manque » interroge les pièces jointes de chaque dossier :
            // sans ce with(), la liste ferait une requête par ligne.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('pieceJointes'))
            ->columns([
                // La référence, et dessous ce dont il s'agit. Beaucoup de dossiers
                // n'ont ni client ni produit — un ticket Lift, une étiquette, un
                // mail d'équipe : sans cette ligne, il fallait les ouvrir un à un.
                TextColumn::make('reference')
                    ->label('Dossier')
                    ->searchable(['reference', 'titre_lift', 'description'])
                    ->sortable()
                    ->weight('medium')
                    ->icon(fn (Cas $record): ?Heroicon => $record->urgent ? Heroicon::ExclamationTriangle : null)
                    ->iconColor('danger')
                    ->tooltip(fn (Cas $record): ?string => $record->urgent ? 'Urgent' : null)
                    ->description(fn (Cas $record): string => str($record->sujet())->limit(70)->value())
                    ->wrap()
                    // Sans plancher, un tableau serré réduit la colonne à « SAV- » :
                    // c'est elle qui cédait la place à toutes les autres.
                    ->extraCellAttributes(['style' => 'min-width: 12rem'])
                    ->placeholder('—'),
                // Le « client » d'un dossier ouvert par un mail de Lift est Lift : un
                // repère technique (voir IngesteurMail), pas quelqu'un à afficher.
                TextColumn::make('client_nom')
                    ->label('Client')
                    ->state(fn (Cas $record): ?string => Partenaires::est($record->client_email)
                        ? null
                        : str($record->client_nom ?: $record->client_email)->limit(34)->value())
                    // Qui, et pour quel matériel. L'adresse e-mail — le mot le plus
                    // long de la ligne, et insécable — passe en info-bulle : affichée,
                    // elle poussait à elle seule le tableau hors de l'écran.
                    ->description(fn (Cas $record): ?string => collect([$record->produit, $record->modele])->filter()->implode(' · ') ?: null)
                    ->tooltip(fn (Cas $record): ?string => Partenaires::est($record->client_email) ? null : $record->client_email)
                    ->searchable(['client_nom', 'client_email', 'produit', 'modele'])
                    ->sortable()
                    ->wrap()
                    ->placeholder('—'),
                // La nature de la demande, lisible d'un coup d'œil : c'est elle
                // qui dit qui doit s'en occuper. Grisée tant qu'elle est
                // présumée, pleine dès qu'un humain a tranché.
                TextColumn::make('categorie')
                    ->label('Nature')
                    ->state(fn (Cas $record): CategorieDossier => $record->categorieEffective())
                    ->badge()
                    ->description(fn (Cas $record): ?string => $record->categorie === null ? 'présumée' : null)
                    // Avant l'envoi, c'est l'information qu'on vient trier : toujours
                    // affichée. Une fois chez Lift, tout est « Garantie Lift » ou
                    // presque : elle cède la place sur un écran étroit.
                    ->visibleFrom(fn (Component $livewire): string => static::avantEnvoi($livewire) ? 'sm' : '2xl'),

                // Le cœur de l'écran : pas un badge « incomplet », mais la liste
                // de ce qu'il faut aller chercher. Nico sait quoi faire sans ouvrir.
                TextColumn::make('manque')
                    ->label('Ce qui manque')
                    ->state(fn (Cas $record): array => RegleCompletude::libellesBloquants($record))
                    ->badge()
                    ->color('danger')
                    ->listWithLineBreaks()
                    ->limitList(2)
                    ->expandableLimitedList()
                    ->placeholder('Rien — dossier complet')
                    // Une fois le dossier parti, il ne manque plus rien : la colonne
                    // n'a de sens que dans les deux files d'avant l'envoi.
                    ->visible(fn (Component $livewire): bool => static::onglet($livewire, [VueDossier::AComplete, VueDossier::AValider])),

                // Où en est Lift, et — s'ils attendent quelque chose — quoi. C'est la
                // colonne qui fait de « Chez Lift » une file de travail : sans elle,
                // vingt tickets se ressemblent et il faut tous les ouvrir.
                TextColumn::make('statut_lift')
                    ->label('Chez Lift')
                    ->state(fn (Cas $record): ?string => $record->etatLift()?->getLabel()
                        ?? ($record->vue() === VueDossier::ChezLift ? 'En attente de leur accusé' : null))
                    ->badge()
                    ->color(fn (Cas $record): string => $record->etatLift()?->getColor() ?? 'gray')
                    ->description(fn (Cas $record): ?string => static::suiviLift($record))
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 12rem'])
                    ->placeholder('—')
                    ->visible(fn (Component $livewire): bool => static::onglet($livewire, [VueDossier::ChezLift, VueDossier::Atelier, VueDossier::Clos])),

                TextColumn::make('ticket_lift')
                    ->label('Ticket Lift')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '—' : "#{$state}")
                    ->url(fn (Cas $record): ?string => $record->lienPortailZendesk())
                    ->openUrlInNewTab()
                    ->color(fn (Cas $record): string => $record->ticket_lift ? 'primary' : 'gray')
                    ->searchable()
                    ->placeholder('—')
                    // Avant l'envoi il n'y a pas de ticket : une colonne de tirets.
                    ->visible(fn (Component $livewire): bool => static::onglet($livewire, [VueDossier::ChezLift, VueDossier::Atelier, VueDossier::Clos])),

                // La date du dernier email du fil, et non celle de la dernière
                // édition du dossier : c'est le client qui rythme le SAV. Le
                // nom de la colonne est celui que `withMax` donne à l'attribut.
                TextColumn::make('messages_max_received_at')
                    ->label('Dernière activité')
                    ->max('messages', 'received_at')
                    ->since()
                    ->dateTimeTooltip('d/m/Y H:i')
                    ->placeholder('—')
                    // La liste est déjà triée par activité : la date est un confort. Avant
                    // l'envoi elle dit depuis quand on attend le client ; ensuite la colonne
                    // « Chez Lift » porte déjà sa date.
                    ->visibleFrom(fn (Component $livewire): string => static::avantEnvoi($livewire) ? 'xl' : '2xl'),

                TextColumn::make('statut')
                    ->label('Statut interne')
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('urgent')
                    ->label('Urgent')
                    ->boolean()
                    ->trueIcon('heroicon-s-exclamation-triangle')
                    ->trueColor('danger')
                    ->falseIcon('heroicon-o-minus')
                    ->falseColor('gray')
                    ->sortable()
                    ->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('numero_serie')
                    ->label('Numéro de série (MHS)')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('tracking')
                    ->label('Numéro de suivi')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('urgent')
                    ->label('Urgents seulement')
                    ->query(fn (Builder $query): Builder => $query->where('urgent', true))
                    ->toggle(),
                SelectFilter::make('categorie')
                    ->label('Nature')
                    ->options(CategorieDossier::class),
                Filter::make('a_classer')
                    ->label('À classer (nature présumée)')
                    ->query(fn (Builder $query): Builder => $query->whereNull('categorie'))
                    ->toggle(),
                Filter::make('reponse_lift')
                    ->label('Réponse de Lift à lire')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('reponse_lift_le'))
                    ->toggle(),
                SelectFilter::make('statut_lift')
                    ->label('État du ticket chez Lift')
                    ->options(EtatLift::class),
                SelectFilter::make('statut')
                    ->label('Statut interne')
                    ->options(StatutCas::class),
            ])
            ->recordActions([
                static::preparerEnvoiLift(),
                // Nom court dans la liste : une ligne peut porter deux gestes, et le
                // second sortait de l'écran. La fiche et l'accueil gardent le nom entier.
                static::reponseTraitee()->label('Traité')->tooltip('Réponse de Lift traitée : le dossier retourne attendre'),
                static::clore(),
                // La ligne entière ouvre la fiche : ici une icône suffit, et laisse
                // la place aux gestes qui, eux, ont besoin de leur nom.
                EditAction::make()->label('Ouvrir')->iconButton()->tooltip('Ouvrir la fiche'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    static::classer(),
                    static::cloreEnMasse(),
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Aucun dossier dans cette vue')
            ->emptyStateDescription('Les dossiers arrivent par mail sur '.config('sav.mailbox').'.');
    }

    /**
     * La liste affiche-t-elle l'une de ces vues ?
     *
     * Chaque file a ses colonnes : montrer « Ce qui manque » à un dossier parti
     * chez Lift, c'est afficher une alerte rouge qui ne veut plus rien dire.
     * Hors de la liste à onglets (une autre page, un test), on montre tout.
     *
     * @param  list<VueDossier>  $vues
     */
    private static function onglet(Component $livewire, array $vues): bool
    {
        if (! property_exists($livewire, 'activeTab')) {
            return true;
        }

        $actif = VueDossier::tryFrom((string) ($livewire->activeTab ?? '')) ?? VueDossier::AComplete;

        return in_array($actif, $vues, true);
    }

    /** Les deux files d'avant l'envoi à Lift : là où l'on classe et où l'on relance. */
    private static function avantEnvoi(Component $livewire): bool
    {
        return static::onglet($livewire, [VueDossier::AComplete, VueDossier::AValider]);
    }

    /**
     * La ligne sous l'état du ticket : ce qu'il y a à faire, sinon depuis quand.
     */
    private static function suiviLift(Cas $record): ?string
    {
        if (filled($record->lift_attend)) {
            return 'À faire : '.str($record->lift_attend)->limit(90);
        }

        if ($record->vue() === VueDossier::ChezLift && $record->reponseLiftATraiter()) {
            return 'Réponse à lire, reçue le '.$record->reponse_lift_le->format('d/m/Y');
        }

        return match (true) {
            $record->statut_lift_le !== null => 'depuis le '.$record->statut_lift_le->format('d/m/Y'),
            $record->envoye_lift_le !== null => 'envoyé le '.$record->envoye_lift_le->format('d/m/Y'),
            default => null,
        };
    }

    /**
     * « C'est vu » : la réponse de Lift a été lue et, s'il le fallait, on y a
     * répondu. Le dossier quitte le haut de la file et retourne attendre.
     *
     * Le clic efface aussi ce que Lift attendait : notre réponse part de la
     * boîte sav@ et ne repasse pas par la relève — l'outil ne peut pas savoir
     * seul qu'elle a été faite.
     */
    public static function reponseTraitee(): Action
    {
        return Action::make('reponse_lift_traitee')
            ->label('Réponse traitée')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('gray')
            ->visible(fn (Cas $record): bool => $record->vue() === VueDossier::ChezLift
                && ($record->reponseLiftATraiter() || filled($record->lift_attend)))
            ->action(function (Cas $record): void {
                $record->forceFill(['reponse_lift_le' => null, 'lift_attend' => null])->save();

                Notification::make()->title('Réponse de Lift marquée comme traitée')->status('success')->send();
            });
    }

    /**
     * Clore : Lift a terminé de son côté, et de notre côté aussi. Proposé sur la
     * ligne seulement quand leur ticket est résolu ou fermé — c'est le moment où
     * la question se pose. Toujours un clic humain, toujours confirmé.
     */
    public static function clore(): Action
    {
        return Action::make('clore')
            ->label('Clore')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Clore ce dossier ?')
            ->modalDescription('Il quitte les files de travail et reste consultable dans « Clos ». Aucun mail n\'est envoyé.')
            ->visible(fn (Cas $record): bool => match ($record->vue()) {
                VueDossier::ChezLift => (bool) $record->etatLift()?->termine(),
                // À l'atelier, c'est la maison qui décide quand c'est fini.
                VueDossier::Atelier => true,
                default => false,
            })
            ->action(fn (Cas $record) => $record->forceFill(['statut' => StatutCas::Clos])->save());
    }

    /** La même chose pour plusieurs dossiers : la reprise d'un historique en compte des dizaines. */
    private static function cloreEnMasse(): BulkAction
    {
        return BulkAction::make('clore_en_masse')
            ->label('Clore ces dossiers')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->requiresConfirmation()
            ->modalDescription('Ils quittent les files de travail et restent consultables dans « Clos ». Aucun mail n\'est envoyé.')
            ->action(fn (Collection $records) => $records->each(
                fn (Cas $cas) => $cas->forceFill(['statut' => StatutCas::Clos])->save(),
            ))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Classer plusieurs dossiers d'un coup.
     *
     * Indispensable à la reprise : la boîte arrive avec des dizaines de mails
     * qui ne sont pas des demandes SAV. Les passer un par un serait dissuasif,
     * et un tri qu'on ne fait pas est un tri qui n'existe pas.
     */
    private static function classer(): BulkAction
    {
        return BulkAction::make('classer')
            ->label('Classer ces dossiers')
            ->icon(Heroicon::OutlinedTag)
            ->schema([
                Select::make('categorie')
                    ->label('Nature de la demande')
                    ->options(CategorieDossier::class)
                    ->required()
                    ->helperText('« Hors SAV » sort le dossier des files sans le supprimer.'),
            ])
            ->action(fn (Collection $records, array $data) => $records->each(
                fn (Cas $cas) => $cas->forceFill(['categorie' => $data['categorie']])->save(),
            ))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * L'action attendue, posée sur la ligne : quand un dossier est complet, il ne
     * reste qu'un geste à faire, et il est visible sans ouvrir la fiche.
     *
     * Elle prépare, elle n'envoie pas : le brouillon est généré s'il manque, puis
     * la fiche s'ouvre pour qu'un humain le relise. L'envoi est un second clic,
     * sur la fiche (voir EditCas) — un mail vers Lift ne part jamais d'un clic
     * unique depuis une liste.
     */
    private static function preparerEnvoiLift(): Action
    {
        return Action::make('preparer_envoi_lift')
            ->label('Valider & préparer l\'envoi Lift')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('success')
            ->button()
            ->visible(fn (Cas $record): bool => VueDossier::de($record) === VueDossier::AValider)
            ->action(function (Cas $record, Component $livewire): void {
                if (blank($record->brouillon_lift) && app(RedacteurLift::class)->estConfigure()) {
                    try {
                        $record->forceFill([
                            'brouillon_lift' => app(RedacteurLift::class)->rediger($record),
                            'brouillon_lift_le' => now(),
                        ])->save();
                    } catch (ExtractionException $e) {
                        Notification::make()
                            ->title('Brouillon non généré')
                            ->status('warning')
                            ->body($e->getMessage().' Le dossier s\'ouvre quand même : rédigez-le à la main.')
                            ->send();
                    }
                }

                $livewire->redirect(CasResource::getUrl('edit', ['record' => $record]));
            });
    }
}
