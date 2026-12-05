<?php

namespace App\Services\Ia;

use App\Enums\DirectionMessage;
use App\Models\Cas;
use App\Models\Message;
use App\Support\Interne;
use App\Support\Partenaires;
use Illuminate\Support\Str;

/**
 * Fait le point sur le fil d'un ticket Lift, en français.
 *
 * Le besoin vient de la file « Chez Lift » : une vingtaine de tickets, chacun
 * une conversation en anglais de cinq à quinze mails noyés dans le gabarit de
 * Zendesk. Pour savoir lequel demande un geste, il fallait tous les ouvrir.
 * Ici, on demande à l'IA deux choses par ticket : **où on en est**, et **ce
 * que Lift attend de nous** — s'ils attendent quelque chose.
 *
 * Elle résume, elle ne décide pas : rien n'est envoyé, aucun statut ne bouge.
 * Et la règle du SAV tient toujours — un n° de suivi est recopié à
 * l'identique, ou laissé vide.
 */
final class AnalysteLift
{
    private const SYSTEME = <<<'TXT'
        Tu assistes le SAV de Lift Foils France, distributeur et réparateur d'eFoils.
        On te donne le fil d'UN ticket ouvert chez le fabricant, Lift Foils (États-Unis),
        via leur Zendesk : les mails du plus ancien au plus récent, la plupart en anglais.
        Les mails marqués LIFT viennent du fabricant ; NOUS, de notre équipe ; CLIENT, du
        client final.

        Tu fais le point pour l'équipe, en français, pour qu'elle sache quoi faire sans
        relire le fil.

        RÉPONDS UNIQUEMENT par cet objet JSON, sans texte autour :
        {
          "point": "2 à 3 phrases : le problème, ce que Lift a répondu ou décidé, où on en est",
          "attend": "ce que Lift attend de NOUS maintenant, en une phrase à l'infinitif (« Envoyer le SO d'origine de la planche »), ou null",
          "tracking": "numéro de suivi d'un colis cité dans le fil, recopié à l'identique, ou null"
        }

        RÈGLES
        - "attend" : seulement une demande encore ouverte dans le DERNIER état du fil. Si
          Lift a résolu ou fermé le ticket, ou s'ils n'ont rien demandé, mets null. Une
          demande à laquelle le fil montre déjà une réponse n'est plus en attente.
        - Cite dans "point" les éléments concrets que Lift a donnés : numéro de RMA, Sales
          Order de remplacement, pièce envoyée, délai — recopiés à l'identique.
        - N'invente JAMAIS un numéro (suivi, RMA, Sales Order, série) ni une décision : ce
          qui n'est pas écrit dans le fil n'existe pas. Dans le doute : null.
        - Ne conclus pas sur la garantie au-delà de ce que Lift a écrit.
        TXT;

    /** Ce que Zendesk ajoute à chaque mail, et qui n'apprend rien. */
    private const GABARIT = [
        '/##-\s*Please type your reply above this line\s*-##/iu',
        '/-{20,}\s*This email is a service from Lift Foils\..*$/isu',
        '/Important note: All support requests must be sent to.*?(?=\n\n|$)/isu',
    ];

    public function __construct(private readonly ClientIa $client) {}

    public function estConfigure(): bool
    {
        return $this->client->estConfigure();
    }

    /**
     * @return array{point: string, attend: ?string, tracking: ?string}
     *
     * @throws ExtractionException
     */
    public function analyser(Cas $cas): array
    {
        $reponse = $this->client->completion([
            ['role' => 'system', 'content' => self::SYSTEME],
            ['role' => 'user', 'content' => $this->fil($cas)],
        ], array_filter([
            'max_tokens' => 600,
            'response_format' => config('sav.ia.json_mode', true) ? ['type' => 'json_object'] : null,
        ]));

        $json = $this->json($reponse);
        $point = $this->texte($json['point'] ?? null);

        if ($point === null) {
            throw new ExtractionException('Point Lift : réponse sans résumé.');
        }

        return [
            'point' => $point,
            'attend' => $this->texte($json['attend'] ?? null),
            'tracking' => $this->texte($json['tracking'] ?? null),
        ];
    }

    /**
     * Le fil soumis au modèle. Quand il déborde, on garde la **fin** : c'est le
     * dernier état qui dit ce qu'il reste à faire, et le mail « Solved » de
     * Zendesk récapitule de toute façon la conversation entière.
     */
    private function fil(Cas $cas): string
    {
        $entete = array_filter([
            "DOSSIER {$cas->reference}",
            filled($cas->ticket_lift) ? "Ticket Lift #{$cas->ticket_lift}" : null,
            filled($cas->titre_lift) ? "Titre du ticket : {$cas->titre_lift}" : null,
            $cas->etatLift() ? "État du ticket selon Zendesk : {$cas->etatLift()->getLabel()}" : null,
        ]);

        $mails = $cas->messages()->orderBy('received_at')->get()
            ->map(fn (Message $message): string => $this->message($message))
            ->implode("\n\n".str_repeat('-', 60)."\n");

        $limite = 24000;

        if (mb_strlen($mails) > $limite) {
            $mails = "[… début du fil omis …]\n".mb_substr($mails, -$limite);
        }

        return implode("\n", $entete)."\n\n".$mails;
    }

    private function message(Message $message): string
    {
        $qui = match (true) {
            $message->direction === DirectionMessage::Outbound, Interne::est($message->from_email),
            Str::lower((string) $message->from_email) === Str::lower((string) config('sav.mailbox')) => 'NOUS',
            Partenaires::est($message->from_email) => 'LIFT',
            default => 'CLIENT',
        };

        $corps = $message->body_text ?: strip_tags((string) $message->body_html);
        $corps = html_entity_decode(strip_tags($corps), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        foreach (self::GABARIT as $motif) {
            $corps = (string) preg_replace($motif, '', $corps);
        }

        $corps = trim((string) preg_replace('/[ \t]+/u', ' ', (string) preg_replace('/\n{3,}/u', "\n\n", $corps)));

        return sprintf(
            "[%s] %s — %s\nObjet : %s\n\n%s",
            $qui,
            $message->received_at?->format('d/m/Y H:i'),
            $message->from_name ?: $message->from_email,
            $message->subject ?: '(aucun objet)',
            Str::limit($corps, 3000),
        );
    }

    /** @return array<string, mixed> */
    private function json(string $reponse): array
    {
        $brut = trim($reponse);
        $debut = strpos($brut, '{');
        $fin = strrpos($brut, '}');

        if ($debut === false || $fin === false || $fin <= $debut) {
            throw new ExtractionException('Point Lift : réponse sans objet JSON — '.Str::limit($brut, 200));
        }

        $json = json_decode(substr($brut, $debut, $fin - $debut + 1), true);

        if (! is_array($json)) {
            throw new ExtractionException('Point Lift : JSON illisible — '.Str::limit($brut, 200));
        }

        return $json;
    }

    private function texte(mixed $valeur): ?string
    {
        if (! is_string($valeur)) {
            return null;
        }

        $valeur = trim($valeur);

        return $valeur === '' || in_array(Str::lower($valeur), ['null', 'none', 'n/a', 'aucun', 'rien'], true)
            ? null
            : $valeur;
    }
}
