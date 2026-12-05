<?php

namespace App\Services\Dossier;

use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Models\Cas;
use App\Support\MailZendesk;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * Ce qu'un mail de Lift change à un dossier. Point unique.
 *
 * Partagé par la relève (un mail arrive) et par le rattrapage (`sav:suivi-lift`,
 * qui rejoue les mails déjà en base) : les deux doivent lire un même mail de la
 * même façon, sans quoi l'historique et le courant divergent.
 *
 * Trois écritures, indépendantes :
 *
 *  - **Le n° de ticket** — et lui seul — fait avancer le statut interne : il
 *    prouve que le dossier est ouvert chez eux (règle du Bloc 4, inchangée).
 *  - **L'état du ticket chez Lift** (`statut_lift`) et son **titre** suivent
 *    l'objet de leurs mails. C'est une information, pas une décision : un
 *    ticket « Résolu » ne clôt pas le dossier, un humain le fait.
 *  - **`reponse_lift_le`** est daté par tout mail qui appelle une lecture. Ni
 *    l'accusé, ni une enquête de satisfaction ne réveillent le dossier.
 */
final class SuiviLift
{
    /**
     * @param  bool  $rejeu  Rattrapage de l’historique : on relit l’état et le titre, mais on ne
     *                       date pas `reponse_lift_le` — un ticket résolu il y a trois mois ne
     *                       doit pas ressurgir comme « réponse à traiter ».
     */
    public static function appliquer(Cas $cas, ?string $sujet, ?string $corps, CarbonInterface $recuLe, bool $rejeu = false): MailZendesk
    {
        $mail = MailZendesk::lire($sujet, $corps);

        // Rattaché par le fil, mais il parle d'un autre ticket : on le garde
        // dans le dossier sans laisser un état étranger s'y écrire.
        $autreTicket = $mail->ticket !== null && filled($cas->ticket_lift) && $cas->ticket_lift !== $mail->ticket;

        $ouverture = $mail->ticket !== null && blank($cas->ticket_lift) && ! $mail->silencieux;

        $maj = [];

        if ($ouverture) {
            $maj['ticket_lift'] = $mail->ticket;
            $maj['statut_lift'] = EtatLift::Ouvert->value;

            // Au rattrapage, on ne rouvre pas ce qu'un humain a rangé : un dossier
            // clos ou passé à l'atelier garde son statut, il gagne juste son ticket.
            if (! $rejeu || in_array($cas->statut, [StatutCas::Nouveau, StatutCas::AttenteClient, StatutCas::EnvoyeLift], true)) {
                $maj['statut'] = StatutCas::AttenteLift;
            }
        }

        if (! $autreTicket && $mail->titre !== null && blank($cas->titre_lift)) {
            $maj['titre_lift'] = $mail->titre;
        }

        // Jamais en arrière : au rejeu comme à la relève, un mail plus ancien
        // que le dernier état connu ne le remplace pas.
        if (! $autreTicket && $mail->etat !== null
            && ($cas->statut_lift_le === null || $recuLe->greaterThanOrEqualTo($cas->statut_lift_le))) {
            $maj['statut_lift'] = $mail->etat->value;
            $maj['statut_lift_le'] = $recuLe;
        }

        // Ce mail demande-t-il qu'un humain le lise ? L'accusé, non : il ne dit
        // que « reçu ». Un mail hors gabarit qui ouvre le dossier, non plus —
        // c'est le comportement d'origine, et c'est lui qui porte l'accusé quand
        // Zendesk répond dans notre propre fil.
        $aLire = ! $rejeu
            && ! $mail->silencieux
            && $mail->etat !== EtatLift::Ouvert
            && ! ($ouverture && $mail->etat === null);

        if ($aLire) {
            $maj['reponse_lift_le'] = $recuLe;

            if ($cas->statut === StatutCas::EnvoyeLift) {
                $maj['statut'] = StatutCas::AttenteLift;
            }
        }

        if ($maj !== []) {
            $cas->forceFill($maj)->save();

            Log::info('Dossier mis à jour par un mail de Lift', [
                'cas' => $cas->reference,
                'ticket_lift' => $cas->ticket_lift,
                'etat_lift' => $cas->statut_lift,
                'statut' => $cas->statut->value,
            ]);
        }

        return $mail;
    }
}
