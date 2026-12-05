<?php

namespace App\Console\Commands;

use App\Enums\DirectionMessage;
use App\Enums\StatutCas;
use App\Models\Cas;
use App\Models\Message;
use App\Services\Dossier\FusionDossiers;
use App\Services\Dossier\RegleCompletude;
use App\Services\Dossier\SuiviLift;
use App\Services\Ia\ServicePointLift;
use App\Support\MailZendesk;
use App\Support\Partenaires;
use App\Support\TicketLift;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Remet l'historique d'équerre avec ce que la relève sait lire aujourd'hui.
 *
 * La relève ne lit un mail qu'une fois, avec le code du jour. Tout ce qu'elle a
 * appris depuis — le titre et l'état des tickets, le n° de ticket caché dans le
 * lien d'une enquête, les mails que l'équipe adresse directement à Lift — manque
 * donc aux dossiers déjà ouverts. Cette commande rejoue les mails **déjà en
 * base** : elle ne relève rien, n'envoie rien, et peut être relancée sans risque.
 *
 * Trois passes, dans cet ordre :
 *
 *  1. **Recoller** les dossiers orphelins : une enquête de satisfaction ou une
 *     réponse qui cite un ticket connu rejoint le dossier de ce ticket.
 *  2. **Constater** les envois faits à la main : un dossier ouvert par un mail
 *     adressé à Lift est chez Lift, pas « à compléter ».
 *  3. **Relire** l'état de chaque ticket dans les mails de Lift, du plus ancien
 *     au plus récent.
 *
 * Aucun mail ne part : les écritures se font hors observateur, et la passe 3 ne
 * « réveille » aucun dossier (voir SuiviLift, mode rejeu).
 */
class RattraperSuiviLift extends Command
{
    protected $signature = 'sav:suivi-lift
                            {--simuler : Afficher ce qui serait fait, sans rien écrire}
                            {--ia : Refaire aussi le point IA de chaque ticket ouvert chez Lift}
                            {--limite= : Nombre maximum de points IA (borne la dépense)}';

    protected $description = 'Rattrape le suivi Lift sur les mails déjà relevés : dossiers orphelins, envois manuels, état des tickets.';

    public function handle(ServicePointLift $point): int
    {
        $simule = (bool) $this->option('simuler');

        if ($simule) {
            $this->components->warn('SIMULATION : rien ne sera écrit.');
        }

        $recolles = $this->recollerLesOrphelins($simule);
        $constates = $this->constaterLesEnvoisManuels($simule);
        $relus = $this->relireLesTickets($simule);
        $rapproches = $this->rapprocherLesOrigines($simule);

        $this->newLine();
        $this->components->twoColumnDetail('Dossiers orphelins recollés', (string) $recolles);
        $this->components->twoColumnDetail('Envois manuels à Lift constatés', (string) $constates);
        $this->components->twoColumnDetail('Tickets dont l\'état a été relu', (string) $relus);
        $this->components->twoColumnDetail('Tickets rapprochés de leur mail d\'origine', (string) $rapproches);

        if ($this->option('ia') && ! $simule) {
            $this->components->twoColumnDetail('Points IA refaits', (string) $this->refaireLesPoints($point));
        }

        return self::SUCCESS;
    }

    /**
     * Passe 1 — un dossier sans ticket, dont un mail cite un ticket que porte un
     * AUTRE dossier, n'est pas un dossier : c'est un morceau de l'autre.
     *
     * Le n° est lu comme à la relève : partout dans un mail de Lift, dans le
     * seul gabarit de l'objet pour les autres expéditeurs. On ne recolle que si
     * tous les mails du dossier désignent le même ticket (ou n'en désignent
     * aucun) : dans le doute, on ne touche à rien.
     */
    private function recollerLesOrphelins(bool $simule): int
    {
        $tickets = Cas::whereNotNull('ticket_lift')->where('ticket_lift', '!=', '')->pluck('id', 'ticket_lift');
        $recolles = 0;

        $orphelins = Cas::query()
            ->where(fn ($q) => $q->whereNull('ticket_lift')->orWhere('ticket_lift', ''))
            ->with('messages')
            ->get();

        foreach ($orphelins as $orphelin) {
            $cites = $orphelin->messages
                ->map(fn (Message $message): ?string => $this->ticketCite($message))
                ->filter()
                ->unique();

            if ($cites->count() !== 1 || ! $tickets->has($cites->first())) {
                continue;
            }

            $cible = Cas::find($tickets[$cites->first()]);

            $this->line(sprintf(
                '  <fg=cyan>%s</> → %s (ticket #%s) : %s',
                $orphelin->reference,
                $cible->reference,
                $cible->ticket_lift,
                str($orphelin->sujet())->limit(60),
            ));

            if (! $simule) {
                FusionDossiers::absorber($cible, $orphelin);
            }

            $recolles++;
        }

        return $recolles;
    }

    private function ticketCite(Message $message): ?string
    {
        return Partenaires::est($message->from_email)
            ? TicketLift::numero($message->subject, $message->body_text ?: $message->body_html)
            : MailZendesk::ticketDeLObjet($message->subject);
    }

    /**
     * Passe 2 — le premier mail du dossier était adressé à Lift : la demande y
     * est, quel que soit celui qui l'a écrite (voir IngesteurMail).
     */
    private function constaterLesEnvoisManuels(bool $simule): int
    {
        $constates = 0;

        $dossiers = Cas::query()
            ->whereIn('statut', [StatutCas::Nouveau, StatutCas::AttenteClient])
            ->with('messages')
            ->get();

        foreach ($dossiers as $cas) {
            $versLift = $cas->messages
                ->where('direction', DirectionMessage::Inbound)
                ->reject(fn (Message $message): bool => Partenaires::est($message->from_email))
                ->sortBy('received_at')
                ->first(fn (Message $message): bool => collect(explode(',', (string) $message->participants))
                    ->contains(fn (string $adresse): bool => Partenaires::est(trim($adresse))));

            if ($versLift === null) {
                continue;
            }

            $this->line(sprintf('  <fg=cyan>%s</> adressé à Lift le %s : %s',
                $cas->reference, $versLift->received_at->format('d/m/Y'), str($cas->sujet())->limit(60)));

            if (! $simule) {
                $this->ecrireSansReveiller($cas, [
                    'statut' => StatutCas::EnvoyeLift,
                    'envoye_lift_le' => $cas->envoye_lift_le ?? $versLift->received_at,
                    'client_avise_lift_le' => $cas->client_avise_lift_le ?? $versLift->received_at,
                ]);
            }

            $constates++;
        }

        return $constates;
    }

    /**
     * Passe 3 — l'état et le titre de chaque ticket, relus dans l'ordre des mails.
     *
     * On repart de zéro pour ces deux champs : c'est ce qui rend la commande
     * rejouable, et ce qui corrige un état écrit par une version antérieure.
     */
    private function relireLesTickets(bool $simule): int
    {
        $relus = 0;

        $dossiers = Cas::query()
            ->whereHas('messages', fn ($q) => $q->where('direction', DirectionMessage::Inbound))
            ->with(['messages' => fn ($q) => $q->orderBy('received_at')])
            ->get();

        foreach ($dossiers as $cas) {
            $mailsLift = $cas->messages->filter(fn (Message $message): bool => Partenaires::est($message->from_email));

            if ($mailsLift->isEmpty()) {
                continue;
            }

            $avant = [$cas->ticket_lift, $cas->titre_lift, $cas->statut_lift];

            if ($simule) {
                $apres = $this->etatSimule($cas, $mailsLift);
            } else {
                Cas::withoutEvents(function () use ($cas, $mailsLift): void {
                    $cas->forceFill(['statut_lift' => null, 'statut_lift_le' => null, 'titre_lift' => null])->save();

                    foreach ($mailsLift as $message) {
                        SuiviLift::appliquer(
                            $cas,
                            $message->subject,
                            $message->body_text ?: $message->body_html,
                            $message->received_at,
                            rejeu: true,
                        );
                    }

                    // Hors observateur, le hook `saving` n'a pas tourné non plus.
                    $cas->forceFill(['complet' => RegleCompletude::estComplet($cas)])->save();
                });

                $apres = [$cas->ticket_lift, $cas->titre_lift, $cas->statut_lift];
            }

            if ($avant !== $apres) {
                $relus++;
                $this->line(sprintf('  <fg=cyan>%s</> #%s — %s — <fg=yellow>%s</>',
                    $cas->reference, $apres[0] ?? '—', $apres[1] ?? '(sans titre)', $apres[2] ?? '—'));
            }
        }

        return $relus;
    }

    /**
     * Passe 4 — le ticket et le mail qui l'a ouvert, quand le fil ne les a pas
     * reliés : même objet, à quelques jours près (voir FusionDossiers).
     *
     * Après la passe 3, forcément : c'est elle qui apprend les titres.
     */
    private function rapprocherLesOrigines(bool $simule): int
    {
        $rapproches = 0;

        foreach (Cas::whereNotNull('titre_lift')->whereNotNull('ticket_lift')->get() as $ticket) {
            $origine = FusionDossiers::origineDe($ticket);

            if ($origine === null) {
                continue;
            }

            $this->line(sprintf('  <fg=cyan>%s</> (ticket #%s) rejoint son mail d\'origine %s : %s',
                $ticket->reference, $ticket->ticket_lift, $origine->reference, str($ticket->titre_lift)->limit(50)));

            if (! $simule) {
                FusionDossiers::absorber($origine, $ticket);
            }

            $rapproches++;
        }

        return $rapproches;
    }

    /**
     * @param  Collection<int, Message>  $mailsLift
     * @return array{?string, ?string, ?string}
     */
    private function etatSimule(Cas $cas, Collection $mailsLift): array
    {
        $ticket = $cas->ticket_lift;
        $titre = null;
        $etat = null;

        foreach ($mailsLift as $message) {
            $lu = MailZendesk::lire($message->subject, $message->body_text ?: $message->body_html);

            if ($lu->silencieux || ($lu->ticket !== null && filled($ticket) && $lu->ticket !== $ticket)) {
                continue;
            }

            $ticket = $ticket ?: $lu->ticket;
            $titre ??= $lu->titre;
            $etat = $lu->etat?->value ?? $etat;
        }

        return [$ticket, $titre, $etat];
    }

    private function refaireLesPoints(ServicePointLift $point): int
    {
        if (! $point->estConfigure()) {
            $this->components->warn('Aucune clé IA configurée : points IA non refaits.');

            return 0;
        }

        $limite = max(0, (int) $this->option('limite')) ?: null;
        $faits = 0;

        $dossiers = Cas::query()
            ->whereNotNull('ticket_lift')
            ->where('statut', '!=', StatutCas::Clos)
            ->orderByDesc('id')
            ->get();

        foreach ($dossiers as $cas) {
            if ($limite !== null && $faits >= $limite) {
                break;
            }

            $ok = false;
            Cas::withoutEvents(function () use ($point, $cas, &$ok): void {
                $ok = $point->pourCas($cas);
            });

            if ($ok) {
                $faits++;
                $this->line(sprintf('  <fg=cyan>%s</> %s', $cas->reference, str((string) $cas->point_lift)->limit(110)));

                if (filled($cas->lift_attend)) {
                    $this->line("     <fg=yellow>Lift attend : {$cas->lift_attend}</>");
                }
            }
        }

        return $faits;
    }

    /**
     * Écrit sur un dossier sans déclencher l'observateur — donc sans mail au
     * client : on régularise de l'historique, on n'annonce rien à personne.
     *
     * @param  array<string, mixed>  $champs
     */
    private function ecrireSansReveiller(Cas $cas, array $champs): void
    {
        Cas::withoutEvents(function () use ($cas, $champs): void {
            $cas->forceFill($champs);
            $cas->complet = RegleCompletude::estComplet($cas);
            $cas->save();
        });
    }
}
