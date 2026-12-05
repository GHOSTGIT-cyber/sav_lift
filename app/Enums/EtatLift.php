<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Où en est le ticket **chez Lift**, tel que leur Zendesk nous l'écrit.
 *
 * À ne pas confondre avec StatutCas, qui dit où en est le dossier **chez nous**.
 * Un ticket « Résolu » côté Lift ne clôt pas le dossier : la pièce de
 * remplacement doit encore arriver, être montée, rendue au client. C'est un
 * humain qui clôt.
 *
 * L'état se lit dans l'objet de leurs mails, qui suit un gabarit fixe (voir
 * App\Support\MailZendesk). Aucune API : leurs mails, lus.
 */
enum EtatLift: string implements HasColor, HasLabel
{
    /** « We Received Your Request » : le ticket existe, personne n'a encore répondu. */
    case Ouvert = 'ouvert';

    /** « Ticket #N - … - New Update » : un agent de Lift a écrit. */
    case Repondu = 'repondu';

    /** « Wrapping up your ticket » : fermeture automatique dans 24 h, sauf réponse de notre part. */
    case ClotureImminente = 'cloture_imminente';

    /** « Ticket #N - … - Solved ». */
    case Resolu = 'resolu';

    /** « Closing out your ticket » : fermé, mais une réponse le rouvre. */
    case Ferme = 'ferme';

    public function getLabel(): string
    {
        return match ($this) {
            self::Ouvert => 'Ouvert',
            self::Repondu => 'Lift a répondu',
            self::ClotureImminente => 'Fermeture sous 24 h',
            self::Resolu => 'Résolu par Lift',
            self::Ferme => 'Fermé par Lift',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Ouvert => 'info',
            self::Repondu => 'orange',
            self::ClotureImminente => 'danger',
            self::Resolu => 'success',
            self::Ferme => 'gray',
        };
    }

    /** Lift considère-t-il l'affaire terminée ? */
    public function termine(): bool
    {
        return in_array($this, [self::Resolu, self::Ferme], true);
    }
}
