<?php

namespace App\Enums;

use App\Models\Cas;
use App\Services\Dossier\RegleCompletude;
// CategorieDossier vit dans ce même namespace ; l'import est implicite.
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;
use Illuminate\Database\Eloquent\Builder;

/**
 * Les cinq — et seules — vues exposées à l'utilisateur.
 *
 * Une vue = une action attendue d'un humain, et le nom de la vue EST
 * l'instruction. Les statuts internes (StatutCas) restent plus fins ; ils se
 * projettent ici. Cette projection est exhaustive : chaque statut tombe dans
 * exactement une vue, aucun dossier ne peut se cacher.
 */
enum VueDossier: string implements HasColor, HasLabel
{
    /** Il manque des pièces bloquantes : la balle est dans le camp du client. */
    case AComplete = 'a_completer';

    /** Complet : plus rien ne manque, ça attend un clic de Nico. */
    case AValider = 'a_valider';

    /** Parti chez Lift, on attend leur réponse. */
    case ChezLift = 'chez_lift';

    /** Diagnostic ou réparation en cours à l'atelier. */
    case Atelier = 'atelier';

    case Clos = 'clos';

    public function getLabel(): string
    {
        return match ($this) {
            self::AComplete => 'À compléter',
            self::AValider => 'À valider',
            self::ChezLift => 'Chez Lift',
            self::Atelier => 'Atelier',
            self::Clos => 'Clos',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::AComplete => 'orange',
            self::AValider => 'success',
            self::ChezLift => 'indigo',
            self::Atelier => 'cyan',
            self::Clos => 'gray',
        };
    }

    /** Le geste attendu dans cette file, en trois mots (widget d'accueil). */
    public function resume(): string
    {
        return match ($this) {
            self::AComplete => 'Réclamer les pièces manquantes',
            self::AValider => 'Relire et envoyer à Lift',
            self::ChezLift => 'Attendre leur réponse',
            self::Atelier => 'Diagnostiquer ou réparer',
            self::Clos => 'Terminés',
        };
    }

    /**
     * La vue d'un dossier. Se lit de bas en haut : d'abord où en est le dossier
     * dans son cycle de vie, et seulement pour ceux qui n'ont pas encore quitté
     * la maison, s'il est complet ou non.
     */
    public static function de(Cas $cas): self
    {
        return match (true) {
            // Un dossier hors SAV n'attend aucun geste : il sort des files par
            // le bas, sans disparaître. Une étiquette d'expédition n'a pas à
            // figurer parmi les demandes clients en attente de photos.
            ! $cas->categorieEffective()->suivie() => self::Clos,
            $cas->statut === StatutCas::Clos => self::Clos,
            in_array($cas->statut, [StatutCas::Atelier, StatutCas::Pret], true) => self::Atelier,
            in_array($cas->statut, [StatutCas::EnvoyeLift, StatutCas::AttenteLift], true) => self::ChezLift,
            // Un devis, une commande, une facture : rien à réclamer au client, rien à
            // envoyer à Lift — c'est la maison qui répond. Sans cette ligne, la
            // dispense de pièces les notait « complets », donc « À valider », avec
            // un bouton d'envoi à Lift sous un devis.
            $cas->categorie === CategorieDossier::Commercial => self::Atelier,
            (bool) $cas->complet => self::AValider,
            default => self::AComplete,
        };
    }

    /**
     * Le même découpage, mais en SQL — pour les onglets et leurs compteurs.
     *
     * S'appuie sur la colonne `complet`, tenue à jour par Cas (voir
     * Cas::rafraichirCompletude) : c'est ce qui permet de compter les dossiers
     * sans charger leurs pièces jointes.
     *
     * @param  Builder<Cas>  $query
     * @return Builder<Cas>
     */
    public function filtrer(Builder $query): Builder
    {
        $enCours = [StatutCas::Nouveau, StatutCas::AttenteClient];

        $suivi = fn (Builder $q): Builder => $q->whereNot(self::horsSav(...));

        // `categorie` est nullable : « n'est pas commercial » doit laisser passer NULL.
        $commercial = CategorieDossier::Commercial->value;
        $pasCommercial = fn (Builder $q): Builder => $q->whereNull('categorie')->orWhere('categorie', '!=', $commercial);

        return match ($this) {
            self::AComplete => $suivi($query)->whereIn('statut', $enCours)->where('complet', false)->where($pasCommercial),
            self::AValider => $suivi($query)->whereIn('statut', $enCours)->where('complet', true)->where($pasCommercial),
            self::ChezLift => $suivi($query)->whereIn('statut', [StatutCas::EnvoyeLift, StatutCas::AttenteLift]),
            self::Atelier => $suivi($query)->where(fn (Builder $q): Builder => $q
                ->whereIn('statut', [StatutCas::Atelier, StatutCas::Pret])
                ->orWhere(fn (Builder $c): Builder => $c
                    ->whereIn('statut', $enCours)
                    ->whereNotNull('categorie')
                    ->where('categorie', $commercial))),
            self::Clos => $query->where(
                fn (Builder $w): Builder => $w->where('statut', StatutCas::Clos)->orWhere(self::horsSav(...)),
            ),
        };
    }

    /**
     * Le pendant SQL de « CategorieDossier::de() vaut HorsSav ».
     *
     * Deux façons de l'être : classé à la main, ou présumé — un dossier dont le
     * « client » est Lift et qui ne porte aucun n° de ticket est une
     * notification orpheline, pas une demande.
     *
     * Ce miroir doit rester exact : `de()` et `filtrer()` sont comparées sur
     * toutes les combinaisons par VueDossierTest. Un écart, et les compteurs
     * des onglets cessent de correspondre à ce que la liste affiche.
     *
     * @param  Builder<Cas>  $query
     */
    private static function horsSav(Builder $query): void
    {
        $partenaires = array_filter(array_map(
            fn ($d): string => mb_strtolower(trim((string) $d)),
            (array) config('sav.expediteurs_partenaires', []),
        ));

        // Attention à la logique à trois valeurs de SQL : `categorie = 'x'`
        // vaut NULL — et non false — sur une colonne nulle, et ce NULL survit
        // au OR puis fait échouer le NOT de `filtrer()`. Chaque comparaison
        // portant sur une colonne nullable est donc rendue insensible au NULL.
        $query
            ->where(fn (Builder $q): Builder => $q
                ->whereNotNull('categorie')
                ->where('categorie', CategorieDossier::HorsSav->value))
            ->orWhere(function (Builder $presume) use ($partenaires): void {
                if ($partenaires === []) {
                    // Aucun partenaire configuré : la présomption ne peut jouer.
                    $presume->whereRaw('1 = 0');

                    return;
                }

                $presume
                    ->whereNull('categorie')
                    ->where(fn (Builder $t): Builder => $t->whereNull('ticket_lift')->orWhere('ticket_lift', ''))
                    ->where(function (Builder $client) use ($partenaires): void {
                        foreach ($partenaires as $domaine) {
                            $client->orWhereRaw("lower(coalesce(client_email, '')) like ?", ['%'.$domaine.'%']);
                        }
                    });
            });
    }

    /**
     * L'instruction affichée en tête de la fiche. Une phrase, à l'impératif :
     * si un écran a besoin d'être expliqué, c'est qu'il est mal nommé.
     */
    public function prochaineAction(Cas $cas): string
    {
        return match ($this) {
            self::AComplete => $this->prochaineActionAComplete($cas),
            self::AValider => 'Vérifier les pièces, relire le brouillon, puis l\'envoyer à Lift.',
            self::ChezLift => $this->prochaineActionChezLift($cas),
            self::Atelier => match (true) {
                $cas->statut === StatutCas::Pret => 'Prévenir le client : son matériel est prêt.',
                $cas->statut === StatutCas::Atelier => 'Diagnostic / réparation en cours à l\'atelier.',
                // Pas encore à l'atelier, et pourtant dans cette file : une demande commerciale.
                default => 'Demande commerciale : y répondre (devis, prix, commande), puis clore le dossier.',
            },
            self::Clos => $cas->categorieEffective()->suivie()
                ? 'Dossier clos. Rien à faire.'
                : 'Classé hors SAV. Rien à faire — reclassez-le s\'il s\'agit bien d\'une demande.',
        };
    }

    private function prochaineActionAComplete(Cas $cas): string
    {
        $manque = implode(', ', RegleCompletude::libellesBloquants($cas));

        if ($cas->relance_client_le === null) {
            return "Relancer le client. Il manque : {$manque}.";
        }

        return sprintf(
            'Relance envoyée le %s. En attente du client : %s.',
            $cas->relance_client_le->format('d/m/Y'),
            $manque,
        );
    }

    /**
     * Chez Lift, « attendre » n'est vrai que la moitié du temps. Du plus pressé
     * au moins pressé : ils vont fermer le ticket, ils nous demandent quelque
     * chose, ils ont terminé, ils ont écrit, ou — enfin — on attend.
     */
    private function prochaineActionChezLift(Cas $cas): string
    {
        $etat = $cas->etatLift();
        $le = $cas->statut_lift_le?->format('d/m/Y');

        if ($etat === EtatLift::ClotureImminente) {
            return "Lift ferme ce ticket sous 24 h (prévenu le {$le}). Leur répondre pour le garder ouvert — sinon, rien à faire.";
        }

        if (filled($cas->lift_attend)) {
            return "Lift attend de nous : {$cas->lift_attend}";
        }

        if ($etat?->termine()) {
            $verbe = $etat === EtatLift::Resolu ? 'résolu' : 'fermé';

            return "Lift a {$verbe} le ticket le {$le}. Appliquer leur solution, puis clore le dossier ou le passer à l'atelier.";
        }

        if ($cas->reponse_lift_le !== null) {
            return "Lift a répondu le {$cas->reponse_lift_le->format('d/m/Y')}. Lire leur message, puis marquer la réponse comme traitée.";
        }

        return blank($cas->ticket_lift)
            ? 'Envoyé à Lift. En attente de leur accusé et du n° de ticket.'
            : "Ticket Lift #{$cas->ticket_lift} ouvert. En attente de leur réponse.";
    }
}
