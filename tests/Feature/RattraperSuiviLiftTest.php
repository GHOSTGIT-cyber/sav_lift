<?php

namespace Tests\Feature;

use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Models\Cas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * `sav:suivi-lift` : l'historique relu avec ce que la relève sait lire
 * aujourd'hui — sans relever, sans envoyer, et rejouable.
 */
class RattraperSuiviLiftTest extends TestCase
{
    use RefreshDatabase;

    private int $compteur = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config()->set('sav.envoi_actif', true);   // si un mail devait partir, on le verrait
        config()->set('sav.mailbox', 'sav@liftfoils.fr');
        config()->set('sav.expediteurs_internes', ['efoilcotedazur.com']);
        config()->set('sav.ia.cle', '');
    }

    /** Un mail déjà en base, tel que la relève d'avant l'a rangé. */
    private function mail(Cas $cas, string $de, string $sujet, string $corps = '', string $date = '2026-08-04 08:00', ?string $participants = 'sav@liftfoils.fr'): void
    {
        $cas->messages()->create([
            'message_id' => 'm'.(++$this->compteur).'@test',
            'direction' => 'inbound',
            'from_email' => $de,
            'participants' => $participants,
            'subject' => $sujet,
            'body_text' => $corps,
            'received_at' => $date,
        ]);
    }

    /** L'historique type : un ticket jamais relu, son enquête orpheline, un mail adressé à Lift. */
    private function historique(): void
    {
        $ticket = Cas::create(['reference' => 'SAV-2026-0001', 'ticket_lift' => '89931', 'statut' => StatutCas::AttenteLift,
            'client_email' => 'support@liftsupport.zendesk.com', 'description' => 'Lift Foils - We Received Your Request']);
        $this->mail($ticket, 'support@liftsupport.zendesk.com', 'Lift Foils - We Received Your Request', 'assigned Ticket #89931', '2026-08-04 08:00');
        $this->mail($ticket, 'support@liftsupport.zendesk.com', '[Lift Foils] Ticket #89931 - screw inserts - New Update', 'Hello', '2026-08-05 08:00');
        $this->mail($ticket, 'support@liftsupport.zendesk.com', '[Lift Foils] Ticket #89931 - screw inserts - Solved', 'Solved', '2026-08-06 08:00');

        $enquete = Cas::create(['reference' => 'SAV-2026-0002', 'client_email' => 'support@liftsupport.zendesk.com']);
        $this->mail($enquete, 'support@liftsupport.zendesk.com', '[screw inserts] Share your feedback with us', 'liftsupport.zendesk.com/hc/requests/89931', '2026-08-08 08:00');

        $manuel = Cas::create(['reference' => 'SAV-2026-0003', 'client_nom' => 'Camille', 'client_email' => 'camille@example.test', 'description' => 'Hc HS']);
        $this->mail($manuel, 'nico@efoilcotedazur.com', 'Hc HS', 'Hi team, HC dead.', '2026-07-31 20:00', 'help@liftfoils.com,sav@liftfoils.fr');
    }

    public function test_l_historique_est_remis_d_equerre_sans_qu_aucun_mail_parte(): void
    {
        $this->historique();

        $this->artisan('sav:suivi-lift')->assertSuccessful();

        // L'enquête a rejoint son ticket ; le dossier orphelin a disparu.
        $this->assertSame(['SAV-2026-0001', 'SAV-2026-0003'], Cas::orderBy('id')->pluck('reference')->all());

        $ticket = Cas::firstWhere('reference', 'SAV-2026-0001');
        $this->assertSame(4, $ticket->messages()->count());
        $this->assertSame('screw inserts', $ticket->titre_lift);
        $this->assertSame(EtatLift::Resolu, $ticket->etatLift());
        // Résolu il y a des mois : le rattrapage ne le fait pas ressurgir.
        $this->assertNull($ticket->reponse_lift_le);

        $manuel = Cas::firstWhere('reference', 'SAV-2026-0003');
        $this->assertSame(StatutCas::EnvoyeLift, $manuel->statut);
        $this->assertTrue($manuel->complet);
        $this->assertSame('2026-07-31', $manuel->envoye_lift_le->toDateString());

        // Le client de ce dossier est réel : il ne doit rien recevoir.
        Mail::assertNothingSent();
    }

    public function test_la_commande_est_rejouable(): void
    {
        $this->historique();

        $this->artisan('sav:suivi-lift')->assertSuccessful();
        $avant = Cas::orderBy('id')->get()->map->only(['reference', 'ticket_lift', 'titre_lift', 'statut_lift', 'statut'])->all();

        $this->artisan('sav:suivi-lift')->assertSuccessful();

        $this->assertEquals($avant, Cas::orderBy('id')->get()->map->only(['reference', 'ticket_lift', 'titre_lift', 'statut_lift', 'statut'])->all());
    }

    public function test_la_simulation_n_ecrit_rien(): void
    {
        $this->historique();

        $this->artisan('sav:suivi-lift --simuler')->assertSuccessful();

        $this->assertSame(3, Cas::count());
        $this->assertNull(Cas::firstWhere('reference', 'SAV-2026-0001')->titre_lift);
        $this->assertSame(StatutCas::Nouveau, Cas::firstWhere('reference', 'SAV-2026-0003')->statut);
    }

    public function test_un_dossier_clos_a_la_main_n_est_pas_rouvert_par_le_rattrapage(): void
    {
        $clos = Cas::create(['reference' => 'SAV-2026-0001', 'statut' => StatutCas::Clos]);
        $this->mail($clos, 'support@liftsupport.zendesk.com', '[Lift Foils] Ticket #90000 - Battery - Solved', 'Solved');

        $this->artisan('sav:suivi-lift')->assertSuccessful();

        $clos->refresh();
        $this->assertSame('90000', $clos->ticket_lift);
        $this->assertSame(StatutCas::Clos, $clos->statut);
    }
}
