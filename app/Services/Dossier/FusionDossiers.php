<?php

namespace App\Services\Dossier;

use App\Enums\DirectionMessage;
use App\Enums\StatutCas;
use App\Models\Cas;
use App\Models\Message;
use App\Models\PieceJointe;
use App\Support\Partenaires;
use App\Support\SujetMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Deux dossiers qui sont la même affaire n'en font qu'un.
 *
 * Le cas se présente quand le fil des mails ne suffit pas à les relier :
 * l'équipe écrit à Lift (dossier A, « adressé à Lift »), et l'accusé de Zendesk,
 * qui répond à un autre message de la discussion, ouvre un dossier B avec le
 * ticket. A a le contenu — le client, le matériel, les photos ; B a le ticket.
 *
 * On ne fusionne que sur un repère sans ambiguïté, et jamais « au plus
 * ressemblant » : un dossier fusionné à tort est bien pire que deux dossiers à
 * rapprocher à la main.
 */
final class FusionDossiers
{
    /** Champs que le dossier gardé reprend de l'autre quand il ne les a pas. */
    private const A_COMPLETER = [
        'client_nom', 'client_telephone', 'produit', 'modele', 'numero_serie', 'sales_order', 'date_achat',
        'contexte', 'categorie', 'ticket_lift', 'titre_lift', 'statut_lift', 'statut_lift_le', 'point_lift',
        'lift_attend', 'point_lift_le', 'reponse_lift_le', 'tracking', 'envoye_lift_le', 'client_avise_lift_le',
        'brouillon_lift', 'brouillon_lift_le',
    ];

    /**
     * Le dossier d'origine d'un ticket dont on vient d'apprendre le titre.
     *
     * Le titre d'un ticket ouvert par mail EST l'objet de ce mail. On cherche
     * donc un dossier sans ticket, déjà constaté « adressé à Lift », dont un
     * mail porte le même objet et précède de peu l'ouverture du ticket — et on
     * n'en veut qu'un seul.
     */
    public static function origineDe(Cas $ticket): ?Cas
    {
        $noyau = SujetMail::noyau($ticket->titre_lift);

        if (blank($ticket->ticket_lift) || mb_strlen($noyau) < 6) {
            return null;
        }

        $ouvertLe = $ticket->messages()->min('received_at');

        if ($ouvertLe === null) {
            return null;
        }

        $ouvertLe = Carbon::parse($ouvertLe);

        $candidats = Message::query()
            ->where('direction', DirectionMessage::Inbound)
            ->where('cas_id', '!=', $ticket->id)
            ->whereBetween('received_at', [$ouvertLe->copy()->subDays(7), $ouvertLe->copy()->addDay()])
            ->whereHas('cas', fn ($q) => $q
                ->where('statut', StatutCas::EnvoyeLift)
                ->where(fn ($t) => $t->whereNull('ticket_lift')->orWhere('ticket_lift', '')))
            ->get(['id', 'cas_id', 'subject'])
            ->filter(fn (Message $message): bool => SujetMail::noyau($message->subject) === $noyau)
            ->pluck('cas_id')
            ->unique();

        return $candidats->count() === 1 ? Cas::find($candidats->first()) : null;
    }

    /**
     * Rapproche un ticket de son dossier d'origine, s'il en a un.
     *
     * @return Cas le dossier qui reste — l'origine si la fusion a eu lieu, sinon le ticket lui-même.
     */
    public static function rapprocher(Cas $ticket): Cas
    {
        $origine = self::origineDe($ticket);

        if ($origine === null) {
            return $ticket;
        }

        self::absorber($origine, $ticket);

        return $origine->refresh();
    }

    /**
     * `$garde` absorbe `$absorbe` : ses mails, ses pièces jointes, et ce qu'il
     * savait de plus. Le dossier absorbé disparaît.
     *
     * Sans événements : fusionner n'est pas un fait à annoncer au client.
     */
    public static function absorber(Cas $garde, Cas $absorbe): void
    {
        DB::transaction(function () use ($garde, $absorbe): void {
            Message::where('cas_id', $absorbe->id)->update(['cas_id' => $garde->id]);
            PieceJointe::where('cas_id', $absorbe->id)->update(['cas_id' => $garde->id]);

            foreach (self::A_COMPLETER as $champ) {
                if (blank($garde->{$champ}) && filled($absorbe->{$champ})) {
                    $garde->{$champ} = $absorbe->{$champ};
                }
            }

            // L'adresse du client, sauf si c'est Lift lui-même (le « client »
            // d'un dossier ouvert par un accusé de Zendesk).
            if (blank($garde->client_email) && filled($absorbe->client_email) && ! Partenaires::est($absorbe->client_email)) {
                $garde->client_email = $absorbe->client_email;
            }

            $garde->urgent = $garde->urgent || $absorbe->urgent;

            // Un ticket ouvert vaut preuve : le dossier attend Lift.
            if (filled($garde->ticket_lift)
                && in_array($garde->statut, [StatutCas::Nouveau, StatutCas::AttenteClient, StatutCas::EnvoyeLift], true)) {
                $garde->statut = StatutCas::AttenteLift;
            }

            Cas::withoutEvents(function () use ($garde, $absorbe): void {
                $absorbe->delete();

                $garde->unsetRelation('pieceJointes');
                $garde->complet = RegleCompletude::estComplet($garde);
                $garde->save();
            });
        });

        Log::info('Dossiers fusionnés', ['garde' => $garde->reference, 'absorbe' => $absorbe->reference]);
    }
}
