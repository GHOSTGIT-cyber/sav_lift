<?php

namespace App\Services\Dossier;

use App\Enums\DirectionMessage;
use App\Models\Cas;
use App\Models\Message;
use App\Services\Mail\MailEntrant;
use App\Support\Interne;
use App\Support\Partenaires;
use Illuminate\Support\Str;

/**
 * Qui est le client de ce dossier ? Point unique.
 *
 * La question se pose parce que **l'équipe n'écrit pas depuis sav@**. Anna
 * répond au client depuis sa propre boîte en nous mettant en copie, Stan
 * transfère un ticket, Flo envoie une photo. Dans ces trois cas l'expéditeur
 * n'est pas le client — et prendre l'expéditeur, c'est inscrire un collègue
 * comme client, puis lui réclamer sa propre facture.
 *
 * La règle est donc : **le client est le premier participant du message qui
 * n'est ni de la maison, ni de chez Lift, ni la boîte SAV elle-même.** On
 * regarde d'abord l'expéditeur (le cas normal : un client nous écrit), puis les
 * destinataires `To` et `Cc` dans l'ordre (le cas « un collègue lui écrit »).
 *
 * L'outil s'adapte ainsi aux habitudes de l'équipe plutôt que d'exiger qu'elles
 * changent : même si personne ne respecte le canal, le dossier retrouve son
 * client.
 */
final class IdentifieClient
{
    /** Le client tel qu'on peut le lire dans ce mail, ou null si aucun n'y figure. */
    public static function dansLeMail(MailEntrant $mail): ?string
    {
        if (self::estUnClient($mail->fromEmail)) {
            return Str::lower($mail->fromEmail);
        }

        foreach ($mail->participants as $adresse) {
            if (self::estUnClient($adresse)) {
                return Str::lower($adresse);
            }
        }

        return null;
    }

    /**
     * Le client d'un dossier, cherché dans tout son fil.
     *
     * Sert au rattrapage : un dossier ouvert par un collègue reste sans client
     * jusqu'à ce qu'un message du fil en révèle un — la réponse du client, ou
     * un mail où un collègue l'a enfin mis en copie.
     *
     * @return array{email: string, nom: ?string}|null
     */
    public static function dansLeFil(Cas $cas): ?array
    {
        /** @var iterable<Message> $messages */
        $messages = $cas->messages()
            ->where('direction', DirectionMessage::Inbound)
            ->orderBy('received_at')
            ->get(['id', 'from_email', 'from_name', 'participants']);

        foreach ($messages as $message) {
            if (self::estUnClient($message->from_email)) {
                return ['email' => Str::lower((string) $message->from_email), 'nom' => $message->from_name];
            }

            foreach (self::participants($message) as $adresse) {
                if (self::estUnClient($adresse)) {
                    // Le nom n'est pas dans les en-têtes de destinataires que
                    // l'on garde : l'humain le complétera depuis la fiche.
                    return ['email' => $adresse, 'nom' => null];
                }
            }
        }

        return null;
    }

    /**
     * Renseigne le client d'un dossier qui n'en a pas encore.
     *
     * N'écrase jamais un client déjà identifié : une saisie humaine, ou le
     * premier client trouvé, priment sur tout mail ultérieur.
     */
    public static function completer(Cas $cas): bool
    {
        if (filled($cas->client_email)) {
            return false;
        }

        $client = self::dansLeFil($cas);

        if ($client === null) {
            return false;
        }

        $cas->forceFill(array_filter([
            'client_email' => $client['email'],
            'client_nom' => $client['nom'],
        ]))->save();

        return true;
    }

    /** @return list<string> */
    private static function participants(Message $message): array
    {
        return array_values(array_filter(array_map(
            'trim',
            explode(',', (string) $message->participants),
        )));
    }

    /**
     * Cette adresse peut-elle être celle d'un client ?
     *
     * Ni l'équipe, ni Lift, ni la boîte SAV — cette dernière figurant dans le
     * `Cc` de presque tous les mails internes, c'est justement elle qu'il ne
     * faut jamais retenir.
     */
    private static function estUnClient(?string $email): bool
    {
        $email = Str::lower(trim((string) $email));

        if ($email === '') {
            return false;
        }

        if ($email === Str::lower((string) config('sav.mailbox'))) {
            return false;
        }

        return ! Interne::est($email) && ! Partenaires::est($email);
    }
}
