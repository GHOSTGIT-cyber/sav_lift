<?php

namespace Tests\Feature;

use App\Enums\CategorieDossier;
use App\Enums\DirectionMessage;
use App\Models\Cas;
use App\Services\Ia\ExtractionException;
use App\Services\Ia\TrieurDossier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le tri par IA. Ce qui est vérifié ici n'est pas la qualité du modèle — elle
 * ne se mesure que sur de vrais mails — mais les garde-fous autour :
 *
 *  - ce qu'on lui donne (tout le fil, expéditeurs qualifiés, pièces jointes) ;
 *  - ce qu'on accepte de lui (catégorie connue, confiance suffisante) ;
 *  - ce qu'on écrit (jamais par-dessus une saisie humaine).
 */
class TrieurDossierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sav.ia.cle', 'cle-de-test');
        config()->set('sav.mailbox', 'sav@liftfoils.fr');
        config()->set('sav.expediteurs_internes', ['efoilcotedazur.com']);
        config()->set('sav.expediteurs_partenaires', ['zendesk.com']);
    }

    /** @param array<string, mixed> $reponse */
    private function repondre(array $reponse): void
    {
        Http::fake([
            '*' => Http::response([
                'choices' => [['message' => ['content' => json_encode($reponse)]]],
            ]),
        ]);
    }

    private function dossier(): Cas
    {
        $cas = Cas::create(['reference' => 'SAV-2026-0001']);

        $cas->messages()->create([
            'message_id' => 'm1@test',
            'direction' => DirectionMessage::Inbound,
            'from_email' => 'contact@efoilcotedazur.com',
            'from_name' => 'Anna',
            'participants' => 'alain@example.test,sav@liftfoils.fr',
            'subject' => 'Problème batterie',
            'body_text' => 'Bonjour Alain, Florian va regarder votre batterie.',
            'received_at' => now(),
        ]);

        return $cas->refresh();
    }

    public function test_le_prompt_donne_tout_le_fil_et_qualifie_les_adresses(): void
    {
        $this->repondre(['categorie' => 'atelier', 'confiance' => 0.9]);

        app(TrieurDossier::class)->trier($this->dossier());

        Http::assertSent(function ($request): bool {
            $contenu = collect($request['messages'])->pluck('content')->implode("\n");

            // L'expéditeur est étiqueté « ÉQUIPE » et le destinataire reste
            // « client potentiel » : c'est la seule déduction que le modèle rate.
            $this->assertStringContainsString('contact@efoilcotedazur.com (ÉQUIPE)', $contenu);
            $this->assertStringContainsString('alain@example.test (client potentiel)', $contenu);
            $this->assertStringContainsString('sav@liftfoils.fr (BOÎTE SAV)', $contenu);
            $this->assertStringContainsString('Florian va regarder votre batterie', $contenu);

            return true;
        });
    }

    public function test_une_categorie_sure_est_retenue(): void
    {
        $this->repondre([
            'categorie' => 'commercial',
            'confiance' => 0.95,
            'motif' => 'Demande de devis pour deux batteries.',
            'client_email' => 'andy@example.test',
        ]);

        $tri = app(TrieurDossier::class)->trier($this->dossier());

        $this->assertSame(CategorieDossier::Commercial, $tri['categorie']);
        $this->assertSame('andy@example.test', $tri['client_email']);
    }

    /**
     * Un faux « hors SAV » ferait disparaître une vraie demande client : sous le
     * seuil, on préfère ne pas classer.
     */
    public function test_une_categorie_incertaine_est_ecartee(): void
    {
        $this->repondre(['categorie' => 'hors_sav', 'confiance' => 0.3]);

        $tri = app(TrieurDossier::class)->trier($this->dossier());

        $this->assertNull($tri['categorie']);
        $this->assertSame(0.3, $tri['confiance']);
    }

    public function test_une_categorie_inventee_est_ignoree(): void
    {
        $this->repondre(['categorie' => 'peut_etre_du_sav', 'confiance' => 1.0]);

        $this->assertNull(app(TrieurDossier::class)->trier($this->dossier())['categorie']);
    }

    /** Les modèles gratuits entourent leur JSON de prose ou de clôtures Markdown. */
    public function test_un_json_entoure_de_prose_reste_lisible(): void
    {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => "Voici le tri :\n```json\n{\"categorie\":\"atelier\",\"confiance\":0.8}\n```\nVoilà."]]],
        ])]);

        $this->assertSame(CategorieDossier::Atelier, app(TrieurDossier::class)->trier($this->dossier())['categorie']);
    }

    public function test_une_reponse_sans_json_leve_une_erreur_claire(): void
    {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => 'Je ne peux pas répondre.']]],
        ])]);

        $this->expectException(ExtractionException::class);

        app(TrieurDossier::class)->trier($this->dossier());
    }

    /** Verbatim ou null : « null » rendu en chaîne ne doit pas devenir un MHS. */
    public function test_les_valeurs_nulles_textuelles_sont_neutralisees(): void
    {
        $this->repondre([
            'categorie' => 'atelier',
            'confiance' => 0.9,
            'mhs' => 'null',
            'sales_order' => 'N/A',
            'client_email' => 'pas une adresse',
        ]);

        $tri = app(TrieurDossier::class)->trier($this->dossier());

        $this->assertNull($tri['mhs']);
        $this->assertNull($tri['sales_order']);
        $this->assertNull($tri['client_email']);
    }

    public function test_la_commande_n_ecrase_pas_une_saisie_humaine(): void
    {
        $cas = $this->dossier();
        $cas->forceFill(['client_email' => 'vrai@client.test', 'numero_serie' => 'MHS-HUMAIN'])->save();

        $this->repondre([
            'categorie' => 'atelier',
            'confiance' => 0.9,
            'client_email' => 'autre@exemple.test',
            'mhs' => 'MHS-IA',
        ]);

        $this->artisan('sav:trier')->assertSuccessful();

        $cas->refresh();

        $this->assertSame('vrai@client.test', $cas->client_email);
        $this->assertSame('MHS-HUMAIN', $cas->numero_serie);
        $this->assertSame(CategorieDossier::Atelier, $cas->categorie);
    }

    public function test_la_simulation_n_ecrit_rien(): void
    {
        $cas = $this->dossier();
        $this->repondre(['categorie' => 'hors_sav', 'confiance' => 0.99]);

        $this->artisan('sav:trier', ['--simuler' => true])->assertSuccessful();

        $this->assertNull($cas->refresh()->categorie);
    }
}
