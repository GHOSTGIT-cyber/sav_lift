<?php

namespace App\Services\Mail;

use App\Enums\CategorieDossier;
use App\Enums\DirectionMessage;
use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Models\Cas;
use App\Models\Message;
use App\Models\PieceJointe;
use App\Services\Dossier\FusionDossiers;
use App\Services\Dossier\IdentifieClient;
use App\Services\Dossier\SuiviLift;
use App\Services\Ia\ServiceExtraction;
use App\Services\Ia\ServicePointLift;
use App\Services\Ia\ServiceTri;
use App\Support\MailZendesk;
use App\Support\NomFichier;
use App\Support\Partenaires;
use App\Support\SujetMail;
use App\Support\TicketLift;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Webklex\PHPIMAP\Attachment;

/**
 * Transforme un mail relevé en dossier — ou le rattache à celui qui existe.
 *
 * Trois invariants gouvernent cette classe :
 *
 *  1. **Idempotence.** Un mail déjà vu (même Message-ID) ne produit rien. La
 *     relève peut donc repasser sur la même fenêtre, être relancée après un
 *     crash, ou tourner deux fois de suite, sans créer de doublon.
 *  2. **Pas de boucle d'auto-réponses.** Le seul mail que l'outil envoie sans
 *     validation humaine est l'accusé de réception ; il ne part qu'à l'ouverture
 *     d'un dossier, jamais vers un robot, jamais vers la boîte SAV elle-même.
 *  3. **Les mails de Lift font avancer le dossier.** Leur Zendesk nous écrit :
 *     son accusé porte le n° de ticket, ses réponses appellent une action. C'est
 *     là toute la « synchro » avec Lift — pas de connexion à leur API (fermée,
 *     401 confirmé au Bloc 3-D), juste leurs mails, lus.
 */
class IngesteurMail
{
    public function __construct(
        private readonly ServiceExtraction $extraction,
        private readonly NotificateurClient $notificateur,
        private readonly ServicePointLift $pointLift,
        private readonly ServiceTri $tri,
    ) {}

    /**
     * Sujets d'auto-réponse, en français comme en anglais.
     *
     * Le cahier des charges disait « sujet commençant par Auto ». On est plus
     * précis à dessein : dans un SAV d'eFoils, « Autonomie batterie très
     * faible » est un sujet de dossier parfaitement légitime, qu'une simple
     * comparaison de préfixe jetterait à la poubelle. On exige donc le mot
     * qui suit (reply / response / automatique…).
     */
    private const SUJETS_AUTOMATIQUES = '/^\s*(?:(?:re|fw|fwd|tr)\s*:\s*)*(?:'
        .'auto(?:matic)?[\s\-_]*(?:reply|response|answer)'
        .'|auto\s*:'
        .'|out\s+of\s+(?:the\s+)?office'
        .'|r[ée]ponse\s+automatique'
        .'|message\s+d[\'’]absence'
        .'|absence\s+du\s+bureau'
        .')/iu';

    /** Comparé en sous-chaîne sur l'adresse complète de l'expéditeur. */
    private const EXPEDITEURS_ROBOTS = ['noreply', 'no-reply', 'mailer-daemon', 'postmaster'];

    /**
     * Objets de Zendesk identiques pour tous les dossiers — donc inutilisables
     * pour en désigner un. Comparés au noyau (voir App\Support\SujetMail).
     */
    private const SUJETS_GENERIQUES = [
        'lift foils - we received your request',
        'lift foils sign-up attempt',
        'share your feedback with us',
    ];

    /** Valeurs de l'en-tête `Precedence` qui signalent un envoi non sollicité. */
    private const PRECEDENCES_AUTOMATIQUES = ['bulk', 'auto_reply', 'list', 'junk'];

    public function ingerer(MailEntrant $mail): ResultatIngestion
    {
        if (Message::where('message_id', $mail->messageId)->exists()) {
            return ResultatIngestion::Doublon;
        }

        if ($raison = $this->raisonDIgnorer($mail)) {
            Log::info('Mail ignoré par la relève SAV', [
                'message_id' => $mail->messageId,
                'from' => $mail->fromEmail,
                'raison' => $raison,
            ]);

            return ResultatIngestion::Ignore;
        }

        $partenaire = $this->estPartenaire($mail->fromEmail);

        if ($cas = $this->casCorrespondant($mail)) {
            $this->enregistrer($mail, $cas);
            $cas->refresh();

            // Rattrapage : un dossier ouvert par un collègue reste sans client
            // jusqu'à ce qu'un message du fil en révèle un — la réponse du
            // client, ou le mail où on l'a enfin mis en copie.
            IdentifieClient::completer($cas);

            Log::info('Mail rattaché à un dossier existant', [
                'cas' => $cas->reference,
                'message_id' => $mail->messageId,
            ]);

            if ($partenaire) {
                // Lift qui écrit, c'est le dossier qui avance : n° de ticket capté,
                // statut mis à jour. On ne ré-extrait pas — leurs mails parlent de
                // RMA et de logistique, pas du matériel du client.
                $this->suivreLift($cas, $mail);

                return ResultatIngestion::Rattache;
            }

            $this->constaterEnvoiALift($cas, $mail);

            // Dans le fil d'un ticket Lift, ce qui change n'est plus le matériel du
            // client mais l'état de la conversation : c'est le point qu'on refait.
            if (filled($cas->ticket_lift)) {
                $this->pointLift->pourCas($cas->refresh());

                return ResultatIngestion::Rattache;
            }

            // Une réponse du client peut apporter l'info qui manquait (le MHS, la
            // facture) : on ré-extrait pour compléter le dossier (sans écrasement).
            $this->extraction->pourCas($cas);

            return ResultatIngestion::Rattache;
        }

        // Une enquête de satisfaction, une notification de compte ou un message
        // d’absence de Lift qu’on ne sait rattacher à rien n’est pas un dossier :
        // ni demande, ni réponse. (Rattachable, elle rejoint son fil plus haut.)
        if ($partenaire && MailZendesk::lire($mail->subject, $this->corpsPourLift($mail))->silencieux) {
            Log::info('Notification Lift sans dossier : ignorée', [
                'message_id' => $mail->messageId,
                'sujet' => $mail->subject,
            ]);

            return ResultatIngestion::Ignore;
        }

        $cas = $this->enregistrer($mail, null);

        Log::info('Dossier SAV ouvert par mail', [
            'cas' => $cas->reference,
            'from' => $mail->fromEmail,
        ]);

        // Un mail de Lift qu'on n'a pas su rattacher ouvre quand même un dossier
        // (mieux vaut un dossier à recoller qu'un mail perdu), mais il ne reçoit ni
        // extraction ni accusé : ce n'est pas une demande client.
        if ($partenaire) {
            $this->suivreLift($cas, $mail);

            return ResultatIngestion::NouveauDossier;
        }

        // Extraction hors de la transaction d'écriture (appel réseau lent) et non
        // bloquante : un échec marque le dossier sans empêcher l'accusé.
        //
        // L'ordre compte : l'accusé part APRÈS l'extraction, car c'est elle qui
        // détermine ce qu'il reste à réclamer au client. Un accusé envoyé avant
        // redemanderait des pièces déjà fournies dans le mail qu'on vient de lire.
        $this->extraction->pourCas($cas);

        // Le tri vient ensuite : de quoi s'agit-il, et qui est le client ? Il
        // propose (l'humain corrige d'un clic), mais il propose AVANT l'accusé —
        // c'est lui qui évite d'écrire « il nous manque vos photos » à quelqu'un
        // qui demandait un devis ou transmettait une étiquette d'expédition.
        $this->tri->pourCas($cas->refresh());

        $cas->refresh();

        if ($this->constaterEnvoiALift($cas, $mail)) {
            return ResultatIngestion::NouveauDossier;
        }

        // L'accusé réclame les pièces d'un dossier SAV : il n'a de sens que pour
        // une demande SAV. Une nature incertaine reste présumée « Atelier » — donc
        // accusée, comme avant.
        if (in_array($cas->categorieEffective(), [CategorieDossier::GarantieLift, CategorieDossier::Atelier], true)) {
            $this->notificateur->accuserReception($cas, $mail->messageId);
        }

        return ResultatIngestion::NouveauDossier;
    }

    /**
     * Ce qu'un mail de Lift nous apprend : le n° de leur ticket, et le fait
     * qu'ils ont répondu. C'est là toute la « synchro » : le dossier avance
     * parce que Lift a écrit, pas parce qu'on a interrogé une API.
     *
     * **Le n° de ticket est le seul signal qui fait avancer le statut.** Il est
     * la preuve que le dossier est bel et bien ouvert chez eux — y compris si
     * Nico leur a écrit à la main, sans passer par le bouton. Tout autre mail de
     * Lift ne fait que renseigner : l'état et le titre de leur ticket, et
     * `reponse_lift_le` — « ils ont répondu, à traiter ».
     * Sans cette règle, n'importe quelle notification Zendesk égarée pousserait
     * un dossier « Chez Lift » alors qu'il n'y est jamais allé.
     */
    private function suivreLift(Cas $cas, MailEntrant $mail): void
    {
        // La lecture elle-même vit dans SuiviLift : le rattrapage de
        // l’historique (`sav:suivi-lift`) doit lire un mail exactement comme ici.
        $lu = SuiviLift::appliquer($cas, $mail->subject, $this->corpsPourLift($mail), $mail->receivedAt);

        // Un agent a écrit quelque chose : on demande à l’IA de faire le point
        // sur le fil (ce que Lift a dit, ce qu’ils attendent de nous). Ni un
        // accusé ni une enquête ne valent un appel.
        // Le ticket vient d'apprendre son titre : c'est l'objet du mail qui l'a
        // ouvert. Si ce mail a son propre dossier (l'équipe a écrit à Lift, et
        // Zendesk a répondu hors du fil), les deux n'en font plus qu'un.
        if ($cas->wasChanged('titre_lift')) {
            $cas = FusionDossiers::rapprocher($cas);
        }

        if (! $lu->silencieux && $lu->etat !== EtatLift::Ouvert) {
            $this->pointLift->pourCas($cas->refresh());
        }
    }

    /**
     * Ce mail a-t-il été adressé à Lift ? Alors le dossier y est : on le constate.
     *
     * L'équipe n'ouvre pas ses tickets par l'outil. Elle écrit à help@liftfoils.com
     * depuis sa propre boîte, sav@ en copie — et les revendeurs font de même. Ces
     * mails ouvraient un dossier « À compléter » qui réclamait au client des
     * photos que Lift avait déjà : douze dossiers sur la vraie boîte.
     *
     * Ce n'est pas un mail DE Lift (dont seul le n° de ticket fait foi) : c'est
     * un mail À Lift, et il prouve à lui seul que la demande leur est parvenue.
     * Leur accusé, en répondant dans ce fil, apportera le ticket.
     *
     * Le client n'est pas avisé : personne ici n'a rien « transmis » — il était
     * en copie du mail, ou il en est l'auteur. `client_avise_lift_le` est donc
     * posé d'office, à la date du mail.
     */
    private function constaterEnvoiALift(Cas $cas, MailEntrant $mail): bool
    {
        if (! in_array($cas->statut, [StatutCas::Nouveau, StatutCas::AttenteClient], true)) {
            return false;
        }

        $versLift = collect($mail->participants)->contains(fn (string $adresse): bool => Partenaires::est($adresse));

        if (! $versLift) {
            return false;
        }

        $cas->forceFill([
            'statut' => StatutCas::EnvoyeLift,
            'envoye_lift_le' => $mail->receivedAt,
            'client_avise_lift_le' => $cas->client_avise_lift_le ?? $mail->receivedAt,
        ])->save();

        Log::info('Dossier constaté chez Lift : mail adressé à Lift', ['cas' => $cas->reference]);

        return true;
    }

    /**
     * Le corps où chercher le n° de ticket : le texte, à défaut le HTML **brut**.
     * Brut, parce que l’enquête de satisfaction ne cite son ticket que dans
     * l’adresse d’un lien — que `strip_tags` ferait disparaître.
     */
    private function corpsPourLift(MailEntrant $mail): ?string
    {
        return filled($mail->bodyText) ? $mail->bodyText : $mail->bodyHtml;
    }

    /**
     * La raison de ne pas traiter ce mail, ou null s'il faut le traiter.
     *
     * Les mails de Lift et de son Zendesk traversent ces gardes **sans être
     * inspectés** : leur accusé est précisément une auto-réponse (il peut porter
     * `Auto-Submitted`, partir d'un `noreply@`, s'intituler « Automatic
     * reply »…), et c'est lui qui contient le n° de ticket. Le jeter, c'est
     * perdre le seul canal de synchro qui nous reste depuis que leur API est
     * fermée. Aucun risque de boucle : on ne répond jamais à un partenaire.
     */
    private function raisonDIgnorer(MailEntrant $mail): ?string
    {
        if ($mail->fromEmail === '') {
            return 'expéditeur illisible';
        }

        if ($mail->fromEmail === Str::lower((string) config('sav.mailbox'))) {
            return 'expéditeur = la boîte SAV elle-même';
        }

        // Un mail qui propose de se désabonner est un envoi de masse — jamais une
        // demande, jamais une réponse. Contrôlé AVANT le passe-droit des
        // partenaires, et c’est le but : Lift nous envoie aussi ses lettres
        // d’information (« Black Friday… »), et chacune ouvrait un dossier. Relevé
        // sur la vraie boîte : les 20 lettres portaient cet en-tête, aucune des
        // notifications de leur Zendesk ne le portait.
        if (filled($mail->listUnsubscribe)) {
            return 'envoi de masse (en-tête List-Unsubscribe)';
        }

        if ($this->estPartenaire($mail->fromEmail)) {
            return null;
        }

        foreach (self::EXPEDITEURS_ROBOTS as $motif) {
            if (str_contains($mail->fromEmail, $motif)) {
                return "expéditeur automatique ({$motif})";
            }
        }

        // RFC 3834 : seule la valeur « no » désigne un message écrit par un
        // humain. Le champ peut porter des paramètres (« auto-replied; owner=… »).
        if ($mail->autoSubmitted !== null && Str::lower(trim(Str::before($mail->autoSubmitted, ';'))) !== 'no') {
            return "en-tête Auto-Submitted: {$mail->autoSubmitted}";
        }

        $precedence = Str::lower(str_replace('-', '_', trim((string) $mail->precedence)));

        if (in_array($precedence, self::PRECEDENCES_AUTOMATIQUES, true)) {
            return "en-tête Precedence: {$mail->precedence}";
        }

        if ($mail->subject !== null && preg_match(self::SUJETS_AUTOMATIQUES, $mail->subject) === 1) {
            return "sujet d'auto-réponse : « {$mail->subject} »";
        }

        return null;
    }

    /**
     * Le dossier auquel ce mail se rattache — par ordre de fiabilité décroissante.
     *
     * Le threading (1) est le seul repère universel : il vaut pour le client qui
     * répond à nos mails comme pour Lift, dont les réponses citent le Message-ID
     * du mail que l'outil a envoyé. Quand il manque, les replis divergent selon
     * l'expéditeur, et c'est délibéré :
     *
     *  - **Lift** se retrouve par son n° de ticket, par notre référence, ou par
     *    l'objet — des repères que Zendesk recopie fidèlement. Sur un mail
     *    client, un « #12345 » ne voudrait rien dire.
     *  - **Tout le monde d'autre** se retrouve par l'objet ET l'adresse
     *    d'expéditeur, jamais par l'objet seul : deux clients qui écrivent
     *    « Problème batterie » ne parlent pas du même dossier.
     */
    private function casCorrespondant(MailEntrant $mail): ?Cas
    {
        if ($cas = $this->casDuFil($mail)) {
            return $cas;
        }

        if ($this->estPartenaire($mail->fromEmail)) {
            return $this->casDuPartenaire($mail);
        }

        // Un client ou un collègue qui répond à une notification de Zendesk garde
        // son objet, gabarit compris : « RE: [Lift Foils] Ticket #900230 - … ». Ce
        // gabarit-là ne s'invente pas — le n° désigne bien un ticket Lift.
        $ticket = MailZendesk::ticketDeLObjet($mail->subject);

        if ($ticket !== null && $cas = Cas::where('ticket_lift', $ticket)->first()) {
            return $cas;
        }

        return $this->casDuMemeExpediteur($mail);
    }

    /**
     * Les repères propres à Lift : n° de ticket, notre référence, puis l'objet.
     *
     * **Le n° de ticket fait autorité, et il est exclusif.** Un mail qui en
     * porte un désigne UN dossier et un seul : s'il ne correspond à aucun
     * dossier connu, c'est un cas neuf, pas un cas à recoller au hasard.
     *
     * Sans cette exclusivité, les replis suivants font des dégâts : les accusés
     * de Zendesk portent tous le même objet (« Lift Foils - We Received Your
     * Request »), si bien que le repli par sujet les collait tous au premier
     * dossier venu. Constaté sur la vraie boîte : un seul dossier avait avalé
     * les accusés de douze tickets différents, et onze n° de ticket étaient
     * perdus.
     */
    private function casDuPartenaire(MailEntrant $mail): ?Cas
    {
        $ticket = TicketLift::numero($mail->subject, $this->corpsPourLift($mail));

        // (2) Le n° de ticket, quand on le connaît déjà : le repère le plus sûr.
        // Un n° inconnu ne disqualifie pas le mail — le tout premier accusé de
        // Lift porte forcément un n° que nous n'avons pas encore : c'est même
        // ainsi qu'un dossier acquiert le sien.
        if ($ticket !== null && $cas = Cas::where('ticket_lift', $ticket)->first()) {
            return $cas;
        }

        // (3) Notre référence, que le brouillon met entre crochets dans l'objet
        // et que Zendesk recopie dans ses réponses.
        if ($reference = SujetMail::reference($mail->subject, $mail->bodyText)) {
            if ($cas = Cas::where('reference', $reference)->first()) {
                return $cas;
            }
        }

        // (4) Le noyau de l'objet. Dernier repli, et le plus fragile : les
        // objets de Zendesk ne sont pas tous porteurs d'identité.
        if ($this->sujetGenerique($mail->subject)) {
            return null;
        }

        $cas = $this->casParSujet($mail->subject);

        // Deux tickets différents ne sont jamais le même dossier. Sans ce
        // contrôle, les accusés successifs — tous intitulés « Lift Foils - We
        // Received Your Request » — s'empilaient sur le premier dossier venu :
        // sur la vraie boîte, un seul dossier avait avalé douze tickets.
        if ($cas !== null && $ticket !== null && filled($cas->ticket_lift) && $cas->ticket_lift !== $ticket) {
            return null;
        }

        return $cas;
    }

    /**
     * Cet objet est-il le même pour tous les dossiers ?
     *
     * Zendesk envoie des mails dont l'objet ne désigne aucun dossier en
     * particulier : l'accusé de réception, la notification de compte, la
     * demande d'avis. Les rapprocher par l'objet revient à les rapprocher au
     * hasard.
     */
    private function sujetGenerique(?string $sujet): bool
    {
        $noyau = SujetMail::noyau($sujet);

        return $noyau !== '' && in_array($noyau, self::SUJETS_GENERIQUES, true);
    }

    /**
     * Le dossier ouvert par ce même expéditeur dont ce mail est la suite.
     *
     * Sans ce repli, un téléphone qui envoie trois photos à la suite ouvrait
     * trois dossiers : ces messages n'ont ni `In-Reply-To` ni, bien souvent,
     * d'objet. Les pièces d'un même cas — l'étiquette MHS, la facture, les
     * photos du défaut — se retrouvaient donc éparpillées, et aucun des
     * fragments ne pouvait être complet.
     *
     * Deux repères, du plus fort au plus faible :
     *
     *  (a) **le même objet, au bruit près** — un « Re: », un « TR: » ou des
     *      crochets en moins, c'est la même conversation ;
     *  (b) **aucun objet** — alors c'est la suite de ce que cet expéditeur
     *      était en train de nous envoyer, à condition que ce soit récent.
     *
     * Trois garde-fous, sans lesquels ce repli fusionnerait des dossiers
     * étrangers : même adresse d'expéditeur, dossier non clos, et une fenêtre
     * de temps (voir la config `sav.rattachement`).
     */
    private function casDuMemeExpediteur(MailEntrant $mail): ?Cas
    {
        if ($mail->fromEmail === '') {
            return null;
        }

        $jours = max(1, (int) config('sav.rattachement.sujet_jours', 30));

        $messages = Message::query()
            ->where('from_email', $mail->fromEmail)
            ->where('direction', DirectionMessage::Inbound)
            ->where('received_at', '>=', $mail->receivedAt->subDays($jours))
            ->whereHas('cas', fn (Builder $query) => $query->where('statut', '!=', StatutCas::Clos->value))
            ->latest('received_at')
            ->limit(50)
            ->get(['id', 'cas_id', 'subject', 'received_at']);

        if ($messages->isEmpty()) {
            return null;
        }

        $noyau = SujetMail::noyau($mail->subject);

        // (a) Un objet qui se réduit au même noyau : même conversation.
        if ($noyau !== '') {
            foreach ($messages as $message) {
                if (SujetMail::noyau($message->subject) === $noyau) {
                    return $message->cas;
                }
            }

            // Un objet qui ne ressemble à rien de connu ouvre un vrai dossier :
            // on ne retombe PAS sur (b), qui le collerait au dernier en date.
            return null;
        }

        // (b) Pas d'objet : la pièce jointe qui manquait, si elle suit de près.
        $heures = max(1, (int) config('sav.rattachement.rafale_heures', 24));
        $dernier = $messages->first();

        return abs($dernier->received_at->diffInHours($mail->receivedAt)) <= $heures
            ? $dernier->cas
            : null;
    }

    /** Le dossier auquel ce mail répond, s'il répond à un mail que l'on connaît. */
    private function casDuFil(MailEntrant $mail): ?Cas
    {
        $ancetres = $mail->ancetres();

        if ($ancetres === []) {
            return null;
        }

        return Message::whereIn('message_id', $ancetres)
            ->latest('received_at')
            ->first()
            ?->cas;
    }

    /**
     * Le dossier dont un message porte le même objet, au bruit près.
     *
     * Comparé en PHP et non en SQL : la normalisation (préfixes, crochets, n° de
     * ticket) n'a pas d'équivalent portable entre SQLite et PostgreSQL. À
     * quelques dizaines de dossiers par mois, la centaine de sujets qu'on relit
     * ici ne coûte rien.
     */
    private function casParSujet(?string $sujet): ?Cas
    {
        $noyau = SujetMail::noyau($sujet);

        if ($noyau === '') {
            return null;
        }

        $messages = Message::query()
            ->whereHas('cas', fn (Builder $query) => $query->where('statut', '!=', StatutCas::Clos->value))
            ->whereNotNull('subject')
            ->latest('received_at')
            ->limit(200)
            ->get(['id', 'cas_id', 'subject']);

        foreach ($messages as $message) {
            if (SujetMail::noyau($message->subject) === $noyau) {
                return $message->cas;
            }
        }

        return null;
    }

    /**
     * Écrit le mail, ses pièces jointes, et le dossier s'il est nouveau.
     *
     * Les fichiers sont écrits *dans* la transaction : si l'insertion échoue,
     * on les efface à la main — un ROLLBACK ne défait pas le disque. L'inverse
     * (écrire après le COMMIT) laisserait des lignes pointant vers le vide.
     */
    private function enregistrer(MailEntrant $mail, ?Cas $cas): Cas
    {
        /** @var list<string> $cheminsEcrits */
        $cheminsEcrits = [];

        try {
            return DB::transaction(function () use ($mail, $cas, &$cheminsEcrits): Cas {
                $cas ??= $this->ouvrirDossier($mail);

                $message = $cas->messages()->create([
                    'message_id' => $mail->messageId,
                    'in_reply_to' => $mail->inReplyTo,
                    'email_references' => $mail->references === [] ? null : implode(' ', $mail->references),
                    'direction' => DirectionMessage::Inbound,
                    'from_email' => $mail->fromEmail,
                    'from_name' => $mail->fromName,
                    'to_email' => $mail->toEmail,
                    'participants' => $mail->participants === [] ? null : implode(',', $mail->participants),
                    'subject' => $mail->subject,
                    'body_text' => $mail->bodyText,
                    'body_html' => $mail->bodyHtml,
                    'received_at' => $mail->receivedAt,
                ]);

                $this->enregistrerPiecesJointes($mail, $cas, $message, $cheminsEcrits);

                return $cas;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($cheminsEcrits);

            throw $e;
        }
    }

    /**
     * Ouvre le dossier.
     *
     * L'expéditeur ne devient le client que s'il en est un. L'équipe écrit à
     * sav@ en permanence — depuis les boîtes de la société, depuis les mails
     * perso avec sav@ en copie — et le vrai client est alors ailleurs dans le
     * fil, quand il y est. Inscrire le collègue comme client, c'est réclamer sa
     * facture à un collègue, et lui envoyer les mails destinés au client.
     *
     * On laisse donc le client vide : le dossier apparaît en « À compléter »
     * avec « Nom et e-mail du client » à renseigner, ce qui est exactement le
     * geste attendu d'un humain.
     */
    private function ouvrirDossier(MailEntrant $mail): Cas
    {
        $client = IdentifieClient::dansLeMail($mail);

        // Un mail de Lift qu'on n'a pas su rattacher garde Lift comme « client ».
        // Ça paraît absurde, et c'est voulu : c'est le seul indice qui permet de
        // reconnaître une notification orpheline et de la sortir des files
        // (CategorieDossier::de). Aucun mail ne peut lui être envoyé de toute
        // façon — NotificateurClient refuse d'écrire à un partenaire.
        $client ??= $this->estPartenaire($mail->fromEmail) ? Str::lower($mail->fromEmail) : null;

        // Le nom ne vaut que si c'est bien l'expéditeur qui est le client :
        // quand on l'a trouvé dans les destinataires, on n'a que son adresse.
        $nom = $client !== null && $client === Str::lower($mail->fromEmail)
            ? $mail->fromName
            : null;

        return Cas::create([
            'reference' => Cas::prochaineReference(),
            'client_nom' => $nom,
            'client_email' => $client,
            'description' => $this->description($mail),
            'statut' => StatutCas::Nouveau,
            'source' => 'email',
        ]);
    }

    private function description(MailEntrant $mail): string
    {
        return trim(implode("\n\n", array_filter([
            $mail->subject,
            Str::limit($mail->texteLisible(), 4000),
        ])));
    }

    /**
     * @param  list<string>  $cheminsEcrits  Rempli au fil de l'eau, pour pouvoir
     *                                       nettoyer le disque si la transaction échoue.
     */
    private function enregistrerPiecesJointes(MailEntrant $mail, Cas $cas, Message $message, array &$cheminsEcrits): void
    {
        $maxOctets = max(1, (int) config('sav.max_attachment_mb', 40)) * 1024 * 1024;
        $disque = Storage::disk('local');

        foreach ($mail->piecesJointes as $piece) {
            $taille = $this->taille($piece);

            if ($taille !== null && $taille > $maxOctets) {
                Log::warning('Pièce jointe ignorée : trop volumineuse', [
                    'cas' => $cas->reference,
                    'filename' => $piece->getFilename(),
                    'octets' => $taille,
                ]);

                continue;
            }

            $contenu = (string) $piece->getContent();

            // Le préfixe aléatoire évite qu'une deuxième « IMG_0001.jpg » du
            // même dossier n'écrase la première ; le nom d'origine reste en base.
            $nom = NomFichier::securiser($piece->getFilename() ?: $piece->getName());
            $chemin = sprintf('sav/%d/%s-%s', $cas->id, Str::random(8), $nom);

            $disque->put($chemin, $contenu);
            $cheminsEcrits[] = $chemin;

            PieceJointe::create([
                'cas_id' => $cas->id,
                'message_id' => $message->id,
                'path' => $chemin,
                'filename' => $piece->getFilename() ?: $nom,
                'mime' => $this->mime($piece),
                'taille' => $taille ?? strlen($contenu),
            ]);
        }
    }

    /**
     * La taille annoncée par la structure MIME.
     *
     * Attention : Webklex décode déjà le contenu en mémoire au moment où il
     * construit l'Attachment. Ce garde-fou évite donc d'écrire un fichier
     * énorme sur le disque, mais pas de le charger. La vraie protection contre
     * l'OOM est en amont, dans la commande, qui refuse de parser le corps d'un
     * message dont la taille IMAP dépasse `sav.max_message_mb`.
     */
    private function taille(Attachment $piece): ?int
    {
        $taille = $piece->getSize();

        return is_numeric($taille) ? (int) $taille : null;
    }

    private function mime(Attachment $piece): ?string
    {
        try {
            // Deviné sur le contenu réel : un client mail qui annonce
            // « application/octet-stream » ne doit pas nous priver de l'aperçu
            // d'une photo d'étiquette MHS.
            return $piece->getMimeType() ?: $piece->getContentType();
        } catch (Throwable) {
            return $piece->getContentType();
        }
    }

    private function estPartenaire(string $email): bool
    {
        return Partenaires::est($email);
    }
}
