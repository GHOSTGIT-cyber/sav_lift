<?php

namespace App\Support;

use App\Enums\EtatLift;

/**
 * Ce qu'un mail du Zendesk de Lift nous apprend, lu dans son gabarit.
 *
 * Leurs mails sont d'une régularité de machine — c'en est une. Relevés sur la
 * vraie boîte (157 mails), ils se réduisent à six formes :
 *
 *   « Lift Foils - We Received Your Request »             → ticket ouvert
 *   « [Lift Foils] Ticket #N - <titre> - New Update »      → un agent a écrit
 *   « [Lift Foils] Wrapping up your ticket #N - <titre> »  → fermeture dans 24 h
 *   « [Lift Foils] Ticket #N - <titre> - Solved »          → résolu
 *   « [Lift Foils] Closing out your ticket #N - <titre> »  → fermé
 *   « [<titre>] Share your feedback with us »              → enquête de satisfaction
 *
 * On en tire trois choses : le n° de ticket, le **titre** que porte le ticket
 * chez eux (« Nicolas Alu Mast » — sans lui, le dossier s'appelle « We Received
 * Your Request »), et l'**état** du ticket.
 *
 * À n'appliquer qu'aux mails de Lift (App\Support\Partenaires) : sur un mail
 * client, ces motifs ne voudraient rien dire.
 */
final readonly class MailZendesk
{
    /** Préfixes de réponse et de transfert, dans les langues des clients mail croisés. */
    private const PREFIXES = '/^\s*(?:(?:re|r|aw|fw|fwd|tr|wg|rép|rep)\s*:\s*)+/iu';

    /** Suffixes d'état des objets « Ticket #N - <titre> - <état> ». */
    private const SUFFIXES = [
        'new update' => EtatLift::Repondu,
        'solved' => EtatLift::Resolu,
        'closed' => EtatLift::Ferme,
        'pending' => EtatLift::Repondu,
        'open' => EtatLift::Repondu,
        'on-hold' => EtatLift::Repondu,
    ];

    /**
     * Notifications qui n'appellent aucune lecture et ne désignent aucun
     * dossier à ouvrir : ni demande, ni réponse.
     */
    private const BRUIT = '/^(?:lift foils sign-up attempt|welcome to lift foils!?'
        .'|auto(?:matic)?[\s\-_]*(?:reply|response)\b.*|out of (?:the )?office\b.*)$/iu';

    private function __construct(
        public ?string $ticket,
        public ?string $titre,
        public ?EtatLift $etat,
        /** Enquête, création de compte, absence : à ranger sans rien réveiller. */
        public bool $silencieux,
    ) {}

    public static function lire(?string $sujet, ?string $corps = null): self
    {
        $ticket = TicketLift::numero($sujet, $corps);
        $objet = trim((string) preg_replace(self::PREFIXES, '', trim((string) $sujet)));

        if (preg_match('/^\[Lift Foils\]\s+Ticket #\d+\s+-\s+(.*)\s+-\s+([\w\- ]+)$/iu', $objet, $m) === 1
            && isset(self::SUFFIXES[mb_strtolower(trim($m[2]))])) {
            return new self($ticket, self::titre($m[1]), self::SUFFIXES[mb_strtolower(trim($m[2]))], false);
        }

        if (preg_match('/^\[Lift Foils\]\s+Wrapping up your ticket #\d+(?:\s+-\s+(.*))?$/iu', $objet, $m) === 1) {
            return new self($ticket, self::titre($m[1] ?? ''), EtatLift::ClotureImminente, false);
        }

        if (preg_match('/^\[Lift Foils\]\s+Closing out your ticket #\d+(?:\s+-\s+(.*))?$/iu', $objet, $m) === 1) {
            return new self($ticket, self::titre($m[1] ?? ''), EtatLift::Ferme, false);
        }

        if (preg_match('/^\[(.+)\]\s+Share your feedback with us$/iu', $objet, $m) === 1) {
            return new self($ticket, self::titre($m[1]), null, true);
        }

        // Sans n° de ticket seulement : l'accusé de Zendesk peut lui-même
        // s'intituler « Automatic reply », et c'est lui qui porte le ticket.
        if ($ticket === null && preg_match(self::BRUIT, $objet) === 1) {
            return new self(null, null, null, true);
        }

        // L'accusé : reconnu à son objet, ou à sa phrase quand Zendesk répond
        // dans le fil d'un mail que nous avons envoyé (l'objet est alors le nôtre).
        if (preg_match('/^Lift Foils - We Received Your Request\b/iu', $objet) === 1
            || preg_match('/request has been received and assigned ticket/iu', (string) $corps) === 1) {
            return new self($ticket, null, EtatLift::Ouvert, false);
        }

        // La mise en copie : « You are registered as a CC on this request (N) ».
        // Zendesk garde alors l'objet d'origine du ticket — c'est son titre —
        // et joint l'historique : pour nous, c'est une réponse à lire.
        if (preg_match('/registered as a CC on this request/iu', (string) $corps) === 1) {
            return new self($ticket, self::titre($objet), EtatLift::Repondu, false);
        }

        // Un mail de Lift hors gabarit (un agent qui écrit en direct) : on ne
        // sait pas en déduire d'état, mais il est à lire.
        return new self($ticket, null, null, false);
    }

    /**
     * Le n° de ticket d'un objet qui suit **exactement** le gabarit de Zendesk.
     *
     * Sert aux mails qui ne viennent pas de Lift : là, un « #12345 » nu ne
     * prouve rien (une commande, une facture…), mais le gabarit entier, si. On
     * ne regarde que l'objet, jamais le corps.
     */
    public static function ticketDeLObjet(?string $sujet): ?string
    {
        $objet = trim((string) preg_replace(self::PREFIXES, '', trim((string) $sujet)));

        return preg_match(
            '/^(?:\[Lift Foils\]\s+(?:Ticket|Wrapping up your ticket|Closing out your ticket)\s+#(\d{3,10})\b'
            .'|Lift Foils - We Received Your Request\s+#(\d{3,10})\b)/iu',
            $objet,
            $m,
        ) === 1 ? ($m[1] ?: $m[2]) : null;
    }

    /** Le titre du ticket, nettoyé ; null s'il ne reste rien d'utile. */
    private static function titre(string $brut): ?string
    {
        $titre = trim((string) preg_replace('/\s+/u', ' ', $brut));

        return $titre === '' ? null : mb_substr($titre, 0, 250);
    }
}
