<?php

namespace App\Enums;

use App\Models\Cas;
use App\Support\Partenaires;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * De quelle nature est la demande — et donc qui doit s'en occuper.
 *
 * Distincte de la **vue** (VueDossier), qui dit où en est le dossier. Ici on
 * dit de quoi il s'agit : une garantie à obtenir de Lift, une réparation à
 * faire à l'atelier, une vente, ou du courrier qui n'a rien à faire dans le SAV.
 *
 * Le tri se lit sur la boîte réelle : sur 73 dossiers relevés, une bonne moitié
 * n'était ni une garantie ni une réparation — étiquettes d'expédition, liens
 * Teams, notifications Google Sheets, demandes de réservation. Tant qu'ils
 * partagent la file des vraies demandes, la file ne veut rien dire.
 */
enum CategorieDossier: string implements HasColor, HasLabel
{
    /** Remplacement sous garantie à obtenir de Lift (ticket ouvert ou à ouvrir). */
    case GarantieLift = 'garantie_lift';

    /** Diagnostic ou réparation faits à la maison. */
    case Atelier = 'atelier';

    /** Devis, vente de pièces, commande — pas du SAV. */
    case Commercial = 'commercial';

    /** Ni SAV ni vente : à sortir des files. */
    case HorsSav = 'hors_sav';

    public function getLabel(): string
    {
        return match ($this) {
            self::GarantieLift => 'Garantie Lift',
            self::Atelier => 'Atelier',
            self::Commercial => 'Commercial',
            self::HorsSav => 'Hors SAV',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::GarantieLift => 'indigo',
            self::Atelier => 'cyan',
            self::Commercial => 'violet',
            self::HorsSav => 'gray',
        };
    }

    /** Cette catégorie attend-elle encore un geste ? (les autres sortent des files). */
    public function suivie(): bool
    {
        return $this !== self::HorsSav;
    }

    /**
     * La catégorie d'un dossier : celle qu'un humain a posée, sinon la
     * présomption.
     *
     * Présumer plutôt qu'exiger une saisie : un dossier qui porte un n° de
     * ticket Lift est, par construction, une demande de garantie. Le reste est
     * présumé « Atelier » — c'est le défaut le plus sûr, puisqu'il garde le
     * dossier dans les files au lieu de l'en faire disparaître.
     */
    public static function de(Cas $cas): self
    {
        if ($cas->categorie !== null) {
            return $cas->categorie;
        }

        if (filled($cas->ticket_lift)) {
            return self::GarantieLift;
        }

        // Un dossier dont le « client » est Lift ou son Zendesk, et qui ne
        // porte aucun n° de ticket, n'est pas une demande : c'est une
        // notification orpheline — invitation à noter le support, tentative de
        // création de compte. Huit d'entre elles occupaient la file « à
        // compléter » en réclamant leurs photos à Zendesk.
        if (Partenaires::est($cas->client_email)) {
            return self::HorsSav;
        }

        return self::Atelier;
    }
}
