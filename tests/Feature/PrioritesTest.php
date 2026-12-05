<?php

namespace Tests\Feature;

use App\Enums\CategorieDossier;
use App\Enums\EtatLift;
use App\Enums\StatutCas;
use App\Enums\VueDossier;
use App\Filament\Resources\Cas\Pages\EditCas;
use App\Filament\Resources\Cas\Pages\ListCas;
use App\Filament\Widgets\AFaireEnPremier;
use App\Filament\Widgets\FilesDattente;
use App\Models\Cas;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Ce que l'écran met en avant : la file « Chez Lift » comme file de travail, et
 * la liste « À faire en premier » de l'accueil.
 */
class PrioritesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAs(User::factory()->create());
        config()->set('sav.ia.cle', '');
        config()->set('sav.expediteurs_partenaires', ['liftfoils.com', 'zendesk.com']);
    }

    private function chezLift(string $reference, array $champs = []): Cas
    {
        $cas = Cas::create(['reference' => $reference, 'statut' => StatutCas::AttenteLift, 'ticket_lift' => '9'.substr($reference, -4)]);
        $cas->forceFill($champs)->save();

        return $cas->refresh();
    }

    // ------------------------------------------------------------ La règle de priorité

    /**
     * `priorite()` (PHP) et `scopePrioritaires` (SQL) doivent désigner les mêmes
     * dossiers, sur toutes les combinaisons — sans quoi la liste de l'accueil
     * montrerait des lignes sans raison, ou en cacherait qui en ont une.
     */
    public function test_la_regle_php_et_son_pendant_sql_concordent(): void
    {
        $n = 0;

        foreach (StatutCas::cases() as $statut) {
            foreach ([null, CategorieDossier::HorsSav, CategorieDossier::GarantieLift] as $categorie) {
                foreach ([false, true] as $urgent) {
                    foreach ([null, EtatLift::Repondu, EtatLift::ClotureImminente, EtatLift::Resolu] as $etat) {
                        foreach ([null, now()] as $reponse) {
                            foreach ([null, '', 'Envoyer le SO'] as $attend) {
                                Cas::create(['reference' => sprintf('SAV-2026-%04d', ++$n), 'statut' => $statut, 'urgent' => $urgent, 'categorie' => $categorie])
                                    ->forceFill(['statut_lift' => $etat?->value, 'reponse_lift_le' => $reponse, 'lift_attend' => $attend])
                                    ->save();
                            }
                        }
                    }
                }
            }
        }

        $attendus = Cas::all()->filter(fn (Cas $cas): bool => $cas->priorite() !== null)->pluck('id')->sort()->values()->all();
        $obtenus = Cas::query()->prioritaires()->pluck('id')->sort()->values()->all();

        $this->assertNotEmpty($attendus);
        $this->assertSame($attendus, $obtenus);
    }

    public function test_le_plus_presse_vient_en_premier(): void
    {
        $lu = $this->chezLift('SAV-2026-0001', ['reponse_lift_le' => now(), 'statut_lift' => EtatLift::Repondu->value]);
        $attend = $this->chezLift('SAV-2026-0002', ['lift_attend' => 'Envoyer le SO d\'origine']);
        $ferme = $this->chezLift('SAV-2026-0003', ['statut_lift' => EtatLift::ClotureImminente->value, 'statut_lift_le' => now()]);
        $tranquille = $this->chezLift('SAV-2026-0004', ['statut_lift' => EtatLift::Ouvert->value]);

        $this->assertSame(
            [$ferme->id, $attend->id, $lu->id],
            Cas::query()->prioritaires()->parPriorite()->pluck('id')->all(),
        );

        Livewire::test(AFaireEnPremier::class)
            ->assertCanSeeTableRecords([$ferme, $attend, $lu], inOrder: true)
            ->assertCanNotSeeTableRecords([$tranquille])
            ->assertSee('Lift ferme le ticket sous 24 h')
            ->assertSee('Lift attend de nous : Envoyer le SO d\'origine');
    }

    // ------------------------------------------------------------ La prochaine action

    public function test_la_prochaine_action_suit_l_etat_du_ticket(): void
    {
        $cas = $this->chezLift('SAV-2026-0001', ['statut_lift' => EtatLift::Ouvert->value]);
        $this->assertStringContainsString('En attente de leur réponse', $cas->prochaineAction());

        $cas->forceFill(['statut_lift' => EtatLift::Repondu->value, 'reponse_lift_le' => now()])->save();
        $this->assertStringContainsString('Lift a répondu', $cas->prochaineAction());

        $cas->forceFill(['lift_attend' => 'Envoyer une photo du connecteur'])->save();
        $this->assertStringContainsString('Lift attend de nous : Envoyer une photo du connecteur', $cas->prochaineAction());

        $cas->forceFill(['statut_lift' => EtatLift::ClotureImminente->value, 'statut_lift_le' => now()])->save();
        $this->assertStringContainsString('sous 24 h', $cas->prochaineAction());

        $cas->forceFill(['statut_lift' => EtatLift::Resolu->value, 'lift_attend' => null])->save();
        $this->assertStringContainsString('Lift a résolu le ticket', $cas->prochaineAction());
        // Résolu chez eux : toujours chez nous, jusqu'à ce qu'un humain close.
        $this->assertSame(VueDossier::ChezLift, $cas->vue());
    }

    public function test_une_demande_commerciale_va_a_la_maison_pas_dans_la_file_d_envoi_a_lift(): void
    {
        $devis = Cas::create(['reference' => 'SAV-2026-0001', 'client_nom' => 'Camille', 'client_email' => 'camille@example.test',
            'description' => 'Devis télécommande', 'categorie' => CategorieDossier::Commercial]);

        // Dispensé de pièces, donc « complet » — et pourtant pas « À valider ».
        $this->assertTrue($devis->complet);
        $this->assertSame(VueDossier::Atelier, $devis->vue());
        $this->assertStringContainsString('Demande commerciale', $devis->prochaineAction());

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::AValider->value)
            ->assertCanNotSeeTableRecords([$devis]);

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::Atelier->value)
            ->assertCanSeeTableRecords([$devis])
            ->assertTableActionHidden('preparer_envoi_lift', $devis)
            ->assertTableActionVisible('clore', $devis);
    }

    // ------------------------------------------------------------ Les gestes de la file

    public function test_reponse_traitee_renvoie_le_dossier_attendre(): void
    {
        $cas = $this->chezLift('SAV-2026-0001', ['reponse_lift_le' => now(), 'lift_attend' => 'Envoyer le SO']);

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::ChezLift->value)
            ->callTableAction('reponse_lift_traitee', $cas);

        $cas->refresh();
        $this->assertNull($cas->reponse_lift_le);
        $this->assertNull($cas->lift_attend);
        $this->assertNull($cas->priorite());
        $this->assertSame(VueDossier::ChezLift, $cas->vue());
    }

    public function test_clore_n_est_propose_que_si_lift_a_termine(): void
    {
        $enCours = $this->chezLift('SAV-2026-0001', ['statut_lift' => EtatLift::Repondu->value]);
        $resolu = $this->chezLift('SAV-2026-0002', ['statut_lift' => EtatLift::Resolu->value]);

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::ChezLift->value)
            ->assertTableActionHidden('clore', $enCours)
            ->assertTableActionVisible('clore', $resolu)
            ->callTableAction('clore', $resolu);

        $this->assertSame(StatutCas::Clos, $resolu->refresh()->statut);
        $this->assertSame(StatutCas::AttenteLift, $enCours->refresh()->statut);
    }

    // ------------------------------------------------------------ Ce que chaque file affiche

    public function test_chaque_file_montre_ses_colonnes(): void
    {
        Cas::create(['reference' => 'SAV-2026-0001', 'client_nom' => 'Incomplet']);
        $this->chezLift('SAV-2026-0002', ['statut_lift' => EtatLift::Resolu->value, 'titre_lift' => 'Battery Martin']);

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::AComplete->value)
            ->assertTableColumnVisible('manque')
            ->assertTableColumnHidden('statut_lift');

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::ChezLift->value)
            ->assertTableColumnHidden('manque')
            ->assertTableColumnVisible('statut_lift')
            // Le dossier s'appelle comme son ticket, pas « We Received Your Request ».
            ->assertSee('Battery Martin')
            ->assertSee('Résolu par Lift');
    }

    public function test_le_client_technique_d_un_dossier_ouvert_par_lift_n_est_pas_affiche(): void
    {
        $this->chezLift('SAV-2026-0001', ['client_email' => 'support@liftsupport.zendesk.com']);

        Livewire::test(ListCas::class)
            ->set('activeTab', VueDossier::ChezLift->value)
            ->assertDontSee('support@liftsupport.zendesk.com');
    }

    public function test_les_tuiles_de_l_accueil_disent_ce_qui_presse(): void
    {
        $this->chezLift('SAV-2026-0001', ['reponse_lift_le' => now(), 'statut_lift' => EtatLift::Repondu->value]);
        $this->chezLift('SAV-2026-0002', ['reponse_lift_le' => now(), 'statut_lift' => EtatLift::Repondu->value]);
        $this->chezLift('SAV-2026-0003', ['statut_lift' => EtatLift::ClotureImminente->value]);
        $this->chezLift('SAV-2026-0004', ['statut_lift' => EtatLift::Resolu->value]);

        Livewire::test(FilesDattente::class)
            ->assertSee('1 ticket fermé sous 24 h')
            ->assertSee('2 réponses à lire')
            ->assertSee('1 terminé chez Lift, à clore');
    }

    public function test_la_fiche_affiche_le_point_lift_et_propose_les_gestes(): void
    {
        $cas = $this->chezLift('SAV-2026-0001', [
            'statut_lift' => EtatLift::Repondu->value,
            'reponse_lift_le' => now(),
            'point_lift' => 'Mât fissuré. Lift prépare un RMA.',
            'lift_attend' => 'Envoyer le SO d\'origine',
            'point_lift_le' => now(),
        ]);

        Livewire::test(EditCas::class, ['record' => $cas->getRouteKey()])
            ->assertSee('Mât fissuré. Lift prépare un RMA.')
            ->assertSee('Envoyer le SO d\'origine')
            ->assertActionVisible('reponse_lift_traitee')
            ->assertActionHidden('clore')
            ->callAction('reponse_lift_traitee');

        $this->assertNull($cas->refresh()->reponse_lift_le);
    }
}
