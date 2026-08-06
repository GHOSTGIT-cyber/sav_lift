<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Les adresses de la maison : l'équipe, ses boîtes perso, ses autres domaines.
 *
 * Symétrique de Partenaires, et pour la même raison : ces gens-là écrivent à
 * sav@ tous les jours, mais ils n'en sont jamais les **clients**. Ils ouvrent
 * des dossiers depuis leur mail perso en mettant sav@ en copie, ils s'envoient
 * des étiquettes d'expédition, ils transfèrent des tickets Lift.
 *
 * Sans cette liste, chacun de ces mails ouvrait un dossier dont le « client »
 * était un collègue — et la file « À compléter » lui réclamait sa facture et
 * ses photos. Sur la vraie boîte, c'est la moitié du bruit.
 *
 * Comparé en sous-chaîne, en minuscules : une entrée peut être une adresse
 * complète (`stan@exemple.fr`) ou un domaine entier (`efoilcotedazur.com`).
 */
final class Interne
{
    public static function est(?string $email): bool
    {
        $email = Str::lower(trim((string) $email));

        if ($email === '') {
            return false;
        }

        foreach ((array) config('sav.expediteurs_internes', []) as $motif) {
            $motif = Str::lower(trim((string) $motif));

            if ($motif !== '' && str_contains($email, $motif)) {
                return true;
            }
        }

        return false;
    }
}
