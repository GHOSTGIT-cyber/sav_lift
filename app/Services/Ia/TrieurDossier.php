<?php

namespace App\Services\Ia;

use App\Enums\CategorieDossier;
use App\Enums\DirectionMessage;
use App\Models\Cas;
use App\Models\Message;
use App\Support\Interne;
use App\Support\Partenaires;
use Illuminate\Support\Str;

/**
 * Le tri d'un dossier par l'IA : de quoi s'agit-il, et qui est le client ?
 *
 * Pourquoi une IA et pas des règles : la nature d'une demande ne se lit que
 * dans le texte. « Etiquette à imprimer » et « Bitonniau cassé » sortent de la
 * même boîte, du même expéditeur, avec la même pièce jointe — seul le contenu
 * les sépare. Toutes les heuristiques essayées avant (expéditeur, objet,
 * pièces jointes) se sont trompées, parce que l'équipe n'a aucune convention.
 *
 * Le tri **propose**, il ne décide pas : il remplit `categorie`, que l'humain
 * corrige d'un clic. Et il n'écrase jamais un champ déjà renseigné — la même
 * politique que Cas::appliquerExtraction.
 */
final class TrieurDossier
{
    /** Les seules valeurs que le modèle a le droit de rendre. */
    private const CATEGORIES = ['garantie_lift', 'atelier', 'commercial', 'hors_sav'];

    /** En dessous, on laisse le dossier non classé plutôt que de risquer un faux. */
    private const CONFIANCE_MINIMALE = 0.6;

    public function __construct(private readonly ClientIa $client) {}

    public function estConfigure(): bool
    {
        return $this->client->estConfigure();
    }

    /**
     * Classe le dossier et renvoie ce que le modèle en a compris.
     *
     * @return array{categorie: ?CategorieDossier, confiance: float, motif: string, client_email: ?string, client_nom: ?string, resume: string, urgent: bool, mhs: ?string, sales_order: ?string, produit: ?string, modele: ?string}
     *
     * @throws ExtractionException
     */
    public function trier(Cas $cas): array
    {
        $reponse = $this->client->completion([
            ['role' => 'system', 'content' => $this->systeme()],
            ['role' => 'user', 'content' => $this->dossier($cas)],
        ], array_filter([
            'max_tokens' => 700,
            'response_format' => config('sav.ia.json_mode', true) ? ['type' => 'json_object'] : null,
        ]));

        return $this->interpreter($reponse);
    }

    /**
     * Le prompt de tri.
     *
     * Trois choses le rendent efficace, et chacune corrige une erreur observée
     * sur de vrais mails :
     *
     *  1. **On lui dit qui est qui.** Sans la liste des adresses de l'équipe, le
     *     modèle prend le collègue qui écrit pour le client — l'erreur la plus
     *     fréquente, parce que c'est ce que dit le champ « De ».
     *  2. **On définit les catégories par des exemples réels**, pas par des
     *     étiquettes. « hors_sav » ne veut rien dire dans l'absolu ; « une
     *     invitation à noter le support Zendesk », si.
     *  3. **On lui demande son motif et sa confiance.** Un tri qu'on ne peut pas
     *     relire ne vaut rien : le motif rend la décision auditable, et la
     *     confiance permet de laisser un dossier non classé plutôt que de le
     *     ranger au hasard — un faux « hors_sav » ferait disparaître une vraie
     *     demande client.
     */
    private function systeme(): string
    {
        $equipe = implode(', ', (array) config('sav.expediteurs_internes', []));
        $partenaires = implode(', ', (array) config('sav.expediteurs_partenaires', []));
        $boite = (string) config('sav.mailbox');

        return <<<TXT
            Tu tries les dossiers du SAV de Lift Foils France, distributeur et réparateur
            d'eFoils. On te donne UN dossier : tous les mails d'un même fil arrivés sur
            la boîte {$boite}. Tu dis de quoi il s'agit et qui en est le client.

            QUI EST QUI — décisif, lis-le avant tout
            - ÉQUIPE (jamais le client) : toute adresse contenant {$equipe}
            - LIFT et son support (jamais le client) : toute adresse contenant {$partenaires}
            - La boîte SAV elle-même : {$boite} (jamais le client)
            - CLIENT : toute autre adresse.
            L'équipe écrit très souvent AU client en mettant la boîte SAV en copie. Le
            client est alors dans « À » ou « Copie », et surtout pas dans « De ». Ne prends
            jamais l'expéditeur pour le client sans avoir vérifié qu'il n'est pas de l'équipe.

            LES QUATRE CATÉGORIES — choisis-en exactement une
            - "garantie_lift" : un produit Lift est en panne ou cassé, et il faudra que Lift
              fournisse une pièce ou un remplacement. Exemples : batterie qui ne charge plus,
              hélice fissurée, télécommande morte, eBox HS, inserts de mât arrachés.
            - "atelier" : diagnostic, réparation ou entretien que NOUS faisons, ou question
              technique d'un client à laquelle on répond. Exemples : code erreur à expliquer,
              surchauffe à diagnostiquer, joint à changer, machine immobilisée à examiner.
            - "commercial" : argent ou logistique, pas de panne. Exemples : demande de devis,
              achat d'une pièce ou d'un accessoire, prix, délai, commande, livraison, facture.
            - "hors_sav" : ni SAV ni vente. Exemples : demande de réservation de cours,
              notification automatique (partage Google Sheets, invitation à noter le support
              Zendesk, tentative de création de compte), étiquette d'expédition que l'équipe
              s'envoie, lien de réunion, message interne sans client, spam, litige juridique.

            RÈGLES ABSOLUES
            - N'invente JAMAIS un numéro de série (MHS), un Sales Order, une date d'achat, un
              nom : recopie-les mot pour mot depuis le texte, ou mets null. Jamais de valeur
              plausible mais absente.
            - Tu classes, tu ne juges pas : ne dis jamais si la garantie s'applique.
            - Dans le doute entre "atelier" et "garantie_lift" : choisis "garantie_lift" si le
              matériel est en panne et qu'un remplacement est plausible, "atelier" sinon.
            - Dans le doute sur "hors_sav" : ne le choisis pas. C'est le seul classement qui
              retire le dossier des files de travail ; un faux "hors_sav" fait disparaître une
              vraie demande client.
            - "confiance" : 1.0 si c'est évident, 0.5 si tu hésites, 0.2 si tu devines. Sois
              honnête — un dossier laissé non classé coûte moins cher qu'un dossier mal classé.

            RÉPONDS UNIQUEMENT par cet objet JSON, sans texte autour :
            {
              "categorie": "garantie_lift|atelier|commercial|hors_sav",
              "confiance": 0.0,
              "motif": "une phrase courte en français disant pourquoi cette catégorie",
              "client_email": "adresse du client, ou null",
              "client_nom": "nom du client, ou null",
              "resume": "une phrase en français : le problème, vu du client",
              "urgent": false,
              "produit": "batterie|telecommande|ebox_esc|moteur|mat|chargeur|planche|foil|aile|autre, ou null",
              "modele": "verbatim (Lift4, LIFT5, MY H3...), ou null",
              "mhs": "verbatim, ou null",
              "sales_order": "verbatim, ou null"
            }
            TXT;
    }

    /**
     * Le dossier tel qu'on le soumet : tous ses mails, en entier, avec les
     * expéditeurs, les destinataires et les pièces jointes.
     *
     * Tout donner est le point important — c'est de n'avoir soumis que le corps
     * des mails, tronqué, que venaient les mauvais classements. Le nom d'une
     * pièce jointe (« Etiquette - 2026-06-22.pdf », « SO68384.pdf ») dit souvent
     * à lui seul de quoi il s'agit.
     */
    private function dossier(Cas $cas): string
    {
        $lignes = ["DOSSIER {$cas->reference}"];

        if (filled($cas->produit) || filled($cas->modele)) {
            $lignes[] = 'Matériel déjà noté : '.trim("{$cas->produit} {$cas->modele}");
        }

        $pieces = $cas->pieceJointes->pluck('filename')->filter()->implode(', ');

        if ($pieces !== '') {
            $lignes[] = "Pièces jointes du dossier : {$pieces}";
        }

        foreach ($cas->messages()->orderBy('received_at')->get() as $message) {
            $lignes[] = '';
            $lignes[] = str_repeat('-', 60);
            $lignes[] = $this->message($message);
        }

        return str(implode("\n", $lignes))->limit(24000, '')->value();
    }

    private function message(Message $message): string
    {
        $sens = $message->direction === DirectionMessage::Outbound ? 'SORTANT (écrit par nous)' : 'ENTRANT';
        $qui = $this->qualifier($message->from_email);

        $entetes = [
            "[{$sens}] {$message->received_at?->format('d/m/Y H:i')}",
            "De : {$message->from_email} ({$qui})".($message->from_name ? " — {$message->from_name}" : ''),
        ];

        if (filled($message->participants)) {
            $entetes[] = 'À / Copie : '.$this->qualifierListe((string) $message->participants);
        }

        $entetes[] = 'Objet : '.($message->subject ?: '(aucun objet)');

        $corps = $message->body_text ?: strip_tags((string) $message->body_html);
        $corps = trim((string) preg_replace('/[ \t]+/u', ' ', html_entity_decode($corps, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return implode("\n", $entetes)."\n\n".Str::limit($corps, 3000);
    }

    /** Étiqueter chaque adresse épargne au modèle la seule déduction qu'il rate. */
    private function qualifier(?string $email): string
    {
        return match (true) {
            Str::lower(trim((string) $email)) === Str::lower((string) config('sav.mailbox')) => 'BOÎTE SAV',
            Interne::est($email) => 'ÉQUIPE',
            Partenaires::est($email) => 'LIFT',
            default => 'client potentiel',
        };
    }

    private function qualifierListe(string $adresses): string
    {
        return collect(explode(',', $adresses))
            ->map(fn (string $a): string => trim($a))
            ->filter()
            ->map(fn (string $a): string => "{$a} ({$this->qualifier($a)})")
            ->implode(', ');
    }

    /**
     * @return array{categorie: ?CategorieDossier, confiance: float, motif: string, client_email: ?string, client_nom: ?string, resume: string, urgent: bool, mhs: ?string, sales_order: ?string, produit: ?string, modele: ?string}
     *
     * @throws ExtractionException
     */
    private function interpreter(string $reponse): array
    {
        $json = $this->json($reponse);

        $categorie = is_string($json['categorie'] ?? null) && in_array($json['categorie'], self::CATEGORIES, true)
            ? CategorieDossier::from($json['categorie'])
            : null;

        $confiance = is_numeric($json['confiance'] ?? null) ? (float) $json['confiance'] : 0.0;

        return [
            // Sous le seuil, on préfère un dossier non classé : la présomption
            // reprend la main, et l'humain tranche.
            'categorie' => $confiance >= self::CONFIANCE_MINIMALE ? $categorie : null,
            'confiance' => $confiance,
            'motif' => $this->texte($json['motif'] ?? null) ?? '',
            'client_email' => $this->email($json['client_email'] ?? null),
            'client_nom' => $this->texte($json['client_nom'] ?? null),
            'resume' => $this->texte($json['resume'] ?? null) ?? '',
            'urgent' => (bool) ($json['urgent'] ?? false),
            'produit' => $this->texte($json['produit'] ?? null),
            'modele' => $this->texte($json['modele'] ?? null),
            'mhs' => $this->texte($json['mhs'] ?? null),
            'sales_order' => $this->texte($json['sales_order'] ?? null),
        ];
    }

    /** @return array<string, mixed> */
    private function json(string $reponse): array
    {
        // Les modèles gratuits entourent volontiers leur JSON de prose ou de
        // clôtures Markdown : on isole le premier objet complet.
        $brut = trim($reponse);
        $debut = strpos($brut, '{');
        $fin = strrpos($brut, '}');

        if ($debut === false || $fin === false || $fin <= $debut) {
            throw new ExtractionException('Tri IA : réponse sans objet JSON — '.Str::limit($brut, 200));
        }

        $json = json_decode(substr($brut, $debut, $fin - $debut + 1), true);

        if (! is_array($json)) {
            throw new ExtractionException('Tri IA : JSON illisible — '.Str::limit($brut, 200));
        }

        return $json;
    }

    private function texte(mixed $valeur): ?string
    {
        if (! is_string($valeur)) {
            return null;
        }

        $valeur = trim($valeur);

        // Les modèles rendent volontiers la chaîne « null » plutôt que null.
        return $valeur === '' || in_array(Str::lower($valeur), ['null', 'none', 'n/a', 'inconnu'], true)
            ? null
            : $valeur;
    }

    private function email(mixed $valeur): ?string
    {
        $valeur = $this->texte($valeur);

        return $valeur !== null && filter_var($valeur, FILTER_VALIDATE_EMAIL) ? Str::lower($valeur) : null;
    }
}
