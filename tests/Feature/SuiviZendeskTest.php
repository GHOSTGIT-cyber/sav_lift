<?php

namespace Tests\Feature;

use App\Enums\CategorieDossier;
use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Enums\VueDossier;
use App\Mail\AccuseReceptionMail;
use App\Mail\TransmisLiftMail;
use App\Models\Cas;
use App\Models\Message;
use App\Services\Mail\IngesteurMail;
use App\Services\Mail\MailEntrant;
use App\Services\Mail\ResultatIngestion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Eml;
use Tests\TestCase;

/**
 * Le suivi des tickets Zendesk de Lift, au-delà du n° de ticket : leur titre,
 * leur état, et ce qui ne doit PAS ouvrir de dossier.
 *
 * Tous les objets de mail sont ceux de la vraie boîte.
 */
class SuiviZendeskTest extends TestCase
{
    use RefreshDatabase;

    private int $compteur = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Mail::fake();
        config()->set('sav.mailbox', 'sav@liftfoils.fr');
        config()->set('mail.from.address', 'sav@liftfoils.fr');
        config()->set('sav.envoi_actif', true);
        config()->set('sav.expediteurs_internes', ['efoilcotedazur.com']);
        config()->set('sav.ia.cle', '');   // pas d'IA, sauf dans les tests qui la branchent
    }

    private function ingerer(Eml $eml): ResultatIngestion
    {
        return app(IngesteurMail::class)->ingerer(MailEntrant::depuis($eml->parser()));
    }

    private function zendesk(string $sujet, string $corps = 'Hello,'): Eml
    {
        return Eml::make()
            ->entete('From', 'Lift Foils <support@liftsupport.zendesk.com>')
            ->entete('Message-ID', '<zd-'.(++$this->compteur).'@zendesk.com>')
            ->sansEntete('In-Reply-To')
            ->entete('Subject', $sujet)
            ->texte($corps);
    }

    private function accuse(string $ticket = '95433'): Eml
    {
        return $this->zendesk(
            'Lift Foils - We Received Your Request',
            "Your request has been received and assigned Ticket #{$ticket}.",
        );
    }

    // ------------------------------------------------------------ La vie d'un ticket

    public function test_le_dossier_suit_le_ticket_de_l_accuse_a_la_resolution(): void
    {
        $this->ingerer($this->accuse());

        $cas = Cas::sole();
        $this->assertSame('95433', $cas->ticket_lift);
        $this->assertSame(EtatLift::Ouvert, $cas->etatLift());
        $this->assertNull($cas->titre_lift);
        // Un accusé ne dit que « reçu » : rien à lire.
        $this->assertFalse($cas->reponseLiftATraiter());

        $this->ingerer($this->zendesk('[Lift Foils] Ticket #95433 - Nicolas Alu Mast - New Update', 'Can you give me the original SO?'));

        $cas->refresh();
        $this->assertSame('Nicolas Alu Mast', $cas->titre_lift);
        $this->assertSame('Nicolas Alu Mast', $cas->sujet());
        $this->assertSame(EtatLift::Repondu, $cas->etatLift());
        $this->assertTrue($cas->reponseLiftATraiter());

        $this->ingerer($this->zendesk('[Lift Foils] Wrapping up your ticket #95433 - Nicolas Alu Mast'));
        $this->assertSame(EtatLift::ClotureImminente, $cas->refresh()->etatLift());

        $this->ingerer($this->zendesk('[Lift Foils] Ticket #95433 - Nicolas Alu Mast - Solved'));

        $cas->refresh();
        $this->assertSame(EtatLift::Resolu, $cas->etatLift());
        // Résolu chez Lift n'est pas clos chez nous : c'est un humain qui clôt.
        $this->assertSame(StatutCas::AttenteLift, $cas->statut);
        $this->assertSame(VueDossier::ChezLift, $cas->vue());
        $this->assertSame(1, Cas::count());
        $this->assertSame(4, $cas->messages()->count());
    }

    public function test_un_mail_plus_ancien_ne_fait_pas_reculer_l_etat(): void
    {
        $this->ingerer($this->accuse());
        $this->ingerer($this->zendesk('[Lift Foils] Ticket #95433 - Mast - Solved')->entete('Date', 'Mon, 10 Aug 2026 10:00:00 +0000'));
        $this->ingerer($this->zendesk('[Lift Foils] Ticket #95433 - Mast - New Update')->entete('Date', 'Thu, 06 Aug 2026 10:00:00 +0000'));

        $this->assertSame(EtatLift::Resolu, Cas::sole()->etatLift());
    }

    // ------------------------------------------------------------ Ce qui n'ouvre pas de dossier

    public function test_l_enquete_de_satisfaction_rejoint_son_ticket_sans_reveiller_le_dossier(): void
    {
        $this->ingerer($this->accuse('89931'));
        $this->ingerer($this->zendesk('[Lift Foils] Ticket #89931 - screw inserts - Solved'));

        $cas = Cas::sole();
        $cas->forceFill(['reponse_lift_le' => null])->save();   // la réponse a été traitée

        $resultat = $this->ingerer($this->zendesk(
            '[screw inserts] Share your feedback with us',
            'how we did on your recent request liftsupport.zendesk.com/hc/requests/89931',
        ));

        $this->assertSame(ResultatIngestion::Rattache, $resultat);
        $this->assertSame(1, Cas::count());
        $cas->refresh();
        $this->assertSame(EtatLift::Resolu, $cas->etatLift());
        $this->assertFalse($cas->reponseLiftATraiter());
    }

    public function test_une_enquete_orpheline_n_ouvre_pas_de_dossier(): void
    {
        $resultat = $this->ingerer($this->zendesk(
            '[screw inserts] Share your feedback with us',
            'liftsupport.zendesk.com/hc/requests/89931',
        ));

        $this->assertSame(ResultatIngestion::Ignore, $resultat);
        $this->assertSame(0, Cas::count());
    }

    public function test_une_lettre_d_information_de_lift_est_ecartee(): void
    {
        $resultat = $this->ingerer(
            $this->zendesk('Black Friday Early Access is Open')
                ->entete('From', 'Lift Foils <hello@liftfoils.com>')
                ->entete('List-Unsubscribe', '<https://liftfoils.com/unsubscribe?u=1>'),
        );

        $this->assertSame(ResultatIngestion::Ignore, $resultat);
        $this->assertSame(0, Cas::count());
    }

    // ------------------------------------------------------------ Les mails adressés à Lift

    public function test_un_mail_de_l_equipe_adresse_a_lift_place_le_dossier_chez_lift_sans_rien_envoyer(): void
    {
        $this->ingerer(
            Eml::make()
                ->entete('From', 'Nico <nico@efoilcotedazur.com>')
                ->entete('To', 'help@liftfoils.com')
                ->entete('Cc', 'sav@liftfoils.fr')
                ->entete('Subject', 'Hc HS')
                ->texte('Hi team, attached HC does not work anymore, water inside.'),
        );

        $cas = Cas::sole();
        $this->assertSame(StatutCas::EnvoyeLift, $cas->statut);
        $this->assertSame(VueDossier::ChezLift, $cas->vue());
        $this->assertNotNull($cas->envoye_lift_le);
        // Lift l'a déjà : on ne réclame plus rien, à personne.
        $this->assertTrue($cas->complet);
        Mail::assertNothingSent();
    }

    public function test_l_accuse_qui_repond_au_mail_de_l_equipe_y_pose_son_ticket(): void
    {
        $this->ingerer(
            Eml::make()
                ->entete('From', 'Nico <nico@efoilcotedazur.com>')
                ->entete('To', 'help@liftfoils.com')
                ->entete('Cc', 'sav@liftfoils.fr')
                ->entete('Message-ID', '<origine@efoilcotedazur.com>')
                ->entete('Subject', 'Hc HS')
                ->texte('Hi team, attached HC does not work anymore.'),
        );

        $this->ingerer($this->accuse('97000')->entete('In-Reply-To', '<origine@efoilcotedazur.com>'));

        $cas = Cas::sole();
        $this->assertSame('97000', $cas->ticket_lift);
        $this->assertSame(StatutCas::AttenteLift, $cas->statut);
    }

    public function test_un_ticket_ouvert_hors_du_fil_rejoint_le_mail_qui_l_a_ouvert(): void
    {
        // L'équipe écrit à Lift…
        $this->ingerer(
            Eml::make()
                ->entete('From', 'Anna <anna@efoilcotedazur.com>')
                ->entete('To', 'help@liftfoils.com')
                ->entete('Cc', 'sav@liftfoils.fr, client@example.test')
                ->entete('Message-ID', '<origine@efoilcotedazur.com>')
                ->entete('Subject', 'RE: Repeated issues with our Lift equipment')
                ->texte('Hello, the customer has the same failure again.'),
        );

        // … Zendesk accuse réception HORS du fil (il répond à un autre message)…
        $this->ingerer($this->accuse('900417'));
        $this->assertSame(2, Cas::count());

        // … puis écrit sous le titre du ticket, qui est l'objet du mail d'origine.
        $this->ingerer($this->zendesk('[Lift Foils] Ticket #900417 - RE: Repeated issues with our Lift equipment - New Update'));

        $cas = Cas::sole();
        $this->assertSame('SAV-'.now()->year.'-0001', $cas->reference);   // le dossier d'origine reste
        $this->assertSame('900417', $cas->ticket_lift);
        $this->assertSame('client@example.test', $cas->client_email);
        $this->assertSame(StatutCas::AttenteLift, $cas->statut);
        $this->assertSame(3, $cas->messages()->count());
        Mail::assertNotSent(TransmisLiftMail::class);
    }

    public function test_la_reponse_d_un_tiers_a_une_notification_zendesk_rejoint_le_ticket(): void
    {
        $this->ingerer($this->accuse('900230'));

        $resultat = $this->ingerer(
            Eml::make()
                ->entete('From', 'Arnaud <arnaud@example.test>')
                ->entete('To', 'support@liftsupport.zendesk.com')
                ->entete('Cc', 'sav@liftfoils.fr')
                ->entete('Message-ID', '<reponse-tiers@example.test>')
                ->entete('Subject', 'RE: [Lift Foils] Ticket #900230 - Other / General - New Update')
                ->texte('Bonjour, voici les photos demandées.'),
        );

        $this->assertSame(ResultatIngestion::Rattache, $resultat);
        $this->assertSame(1, Cas::count());
        Mail::assertNotSent(AccuseReceptionMail::class);
    }

    // ------------------------------------------------------------ L'IA dans la relève

    public function test_le_point_ia_est_refait_quand_un_agent_ecrit_pas_sur_un_accuse(): void
    {
        config()->set('sav.ia.cle', 'cle-de-test');
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'point' => 'Mât aluminium fissuré. Lift demande le SO d\'origine pour créer un RMA.',
            'attend' => 'Envoyer le SO d\'origine de la planche',
            'tracking' => null,
        ])]]]])]);

        $this->ingerer($this->accuse());
        Http::assertNothingSent();

        $this->ingerer($this->zendesk('[Lift Foils] Ticket #95433 - Nicolas Alu Mast - New Update', 'Can you give me the original SO?'));

        Http::assertSentCount(1);
        $cas = Cas::sole();
        $this->assertStringContainsString('RMA', $cas->point_lift);
        $this->assertSame('Envoyer le SO d\'origine de la planche', $cas->lift_attend);
    }

    public function test_une_demande_hors_sav_ne_recoit_pas_d_accuse_reclamant_des_photos(): void
    {
        config()->set('sav.ia.cle', 'cle-de-test');
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'categorie' => 'commercial', 'confiance' => 0.95, 'motif' => 'Demande de devis.',
            'client_email' => null, 'client_nom' => null, 'resume' => 'Devis pour une aile.', 'urgent' => false,
            'produit' => null, 'modele' => null, 'mhs' => null, 'sales_order' => null,
        ])]]]])]);

        $this->ingerer(Eml::make()->entete('Subject', 'Demande de devis')->texte('Bonjour, quel est le prix d\'une aile 200 ?'));

        $this->assertSame(CategorieDossier::Commercial, Cas::sole()->categorie);
        Mail::assertNotSent(AccuseReceptionMail::class);
        $this->assertSame(1, Message::count());
    }
}
