<?php

namespace Tests\Feature;

use App\Services\Ia\ClientIa;
use App\Services\Ia\ExtractionException;
use App\Services\Ia\MailExtractor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Le fournisseur Claude (SAV_IA_FOURNISSEUR=claude), appelé via le SDK officiel.
 *
 * L'API d'Anthropic est mockée par Http::fake() : le SDK passe par la pile HTTP
 * de Laravel. On vérifie ce qui part (protocole Messages, réglages propres à
 * Claude) et la façon dont chaque issue revient aux appelants : toujours un
 * texte, ou une ExtractionException lisible par un humain.
 */
class ClientIaClaudeTest extends TestCase
{
    private const URL = 'https://api.anthropic.com/v1/messages*';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sav.ia.fournisseur', 'claude');
        config()->set('sav.ia.cle', 'sk-ant-test');
        config()->set('sav.ia.claude.modele', 'claude-opus-5-5');
        config()->set('sav.ia.claude.effort', 'medium');
        config()->set('sav.ia.claude.max_tokens', 16000);
        // Pas de nouvelle tentative : un faux 5xx ne doit pas ralentir la suite.
        config()->set('sav.ia.claude.tentatives', 0);
    }

    /**
     * Une réponse de l'API Messages : un bloc de réflexion (vide, comme par
     * défaut sur les modèles récents) suivi du texte.
     *
     * @return array<string, mixed>
     */
    private function reponse(string $texte, string $stopReason = 'end_turn', ?array $stopDetails = null): array
    {
        return [
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-test'],
                ['type' => 'text', 'text' => $texte],
            ],
            'stop_reason' => $stopReason,
            'stop_details' => $stopDetails,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 120, 'output_tokens' => 40],
        ];
    }

    private function client(): ClientIa
    {
        return app(ClientIa::class);
    }

    public function test_la_requete_suit_le_protocole_claude(): void
    {
        Http::fake([self::URL => Http::response($this->reponse('Bonjour.'))]);

        $texte = $this->client()->completion([
            ['role' => 'system', 'content' => 'Consigne système.'],
            ['role' => 'user', 'content' => 'Le mail du client.'],
        ], ['max_tokens' => 700, 'response_format' => ['type' => 'json_object']]);

        $this->assertSame('Bonjour.', $texte);

        Http::assertSent(function (Request $requete): bool {
            $corps = $requete->data();

            return str_starts_with($requete->url(), 'https://api.anthropic.com/v1/messages')
                // La clé vient de la config (le SDK 1.x l'envoie en Bearer).
                && $requete->hasHeader('Authorization', 'Bearer sk-ant-test')
                && str_contains($requete->header('anthropic-beta')[0] ?? '', 'server-side-fallback')
                // La consigne système sort de la conversation.
                && $corps['system'] === 'Consigne système.'
                && $corps['messages'] === [['role' => 'user', 'content' => 'Le mail du client.']]
                && $corps['model'] === 'claude-opus-5-5'
                // Le plafond de l'appelant (700) est remplacé : le raisonnement compte dedans.
                && $corps['max_tokens'] === 16000
                && $corps['output_config'] === ['effort' => 'medium']
                && $corps['fallbacks'] === 'default'
                // Réglages refusés par Claude, ou propres au protocole OpenAI.
                && ! array_key_exists('temperature', $corps)
                && ! array_key_exists('response_format', $corps);
        });
    }

    public function test_l_extraction_complete_fonctionne_avec_claude(): void
    {
        Http::fake([self::URL => Http::response($this->reponse(json_encode([
            'produit' => 'batterie', 'modele' => 'Lift4', 'mhs' => 'MHS-123456',
            'sales_order' => null, 'date_achat' => '12/03/2025',
            'contexte' => 'ne charge plus après un choc', 'urgent' => false,
        ], JSON_UNESCAPED_UNICODE)))]);

        $champs = app(MailExtractor::class)->extract('Ma batterie Lift4 MHS-123456 ne charge plus.');

        $this->assertSame('batterie', $champs['produit']);
        $this->assertSame('MHS-123456', $champs['mhs']);
        $this->assertNull($champs['sales_order']);
    }

    public function test_un_refus_de_claude_est_une_erreur_lisible(): void
    {
        Http::fake([self::URL => Http::response($this->reponse('', 'refusal', [
            'type' => 'refusal', 'category' => 'cyber', 'explanation' => null,
        ]))]);

        $this->expectException(ExtractionException::class);
        $this->expectExceptionMessage('Claude a décliné la demande (cyber)');

        $this->client()->completion([['role' => 'user', 'content' => 'x']]);
    }

    public function test_une_reponse_tronquee_n_est_pas_rendue_comme_valide(): void
    {
        Http::fake([self::URL => Http::response($this->reponse('{"produit": "batt', 'max_tokens'))]);

        $this->expectException(ExtractionException::class);
        $this->expectExceptionMessage('tronquée');

        $this->client()->completion([['role' => 'user', 'content' => 'x']]);
    }

    public function test_une_cle_refusee_est_signalee_comme_telle(): void
    {
        Http::fake([self::URL => Http::response([
            'type' => 'error',
            'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key'],
        ], 401)]);

        $this->expectException(ExtractionException::class);
        $this->expectExceptionMessage('Clé Claude refusée');

        $this->client()->completion([['role' => 'user', 'content' => 'x']]);
    }

    public function test_une_erreur_http_porte_le_statut_et_le_message(): void
    {
        Http::fake([self::URL => Http::response([
            'type' => 'error',
            'error' => ['type' => 'invalid_request_error', 'message' => 'model: not found'],
        ], 400)]);

        try {
            $this->client()->completion([['role' => 'user', 'content' => 'x']]);
            $this->fail('Une ExtractionException était attendue.');
        } catch (ExtractionException $e) {
            $this->assertStringContainsString('HTTP 400', $e->getMessage());
            $this->assertStringContainsString('model: not found', $e->getMessage());
        }
    }

    public function test_sans_cle_claude_l_ia_est_desactivee(): void
    {
        config()->set('sav.ia.cle', '');
        Http::fake();

        $this->assertFalse($this->client()->estConfigure());

        try {
            $this->client()->completion([['role' => 'user', 'content' => 'x']]);
            $this->fail('Une ExtractionException était attendue.');
        } catch (ExtractionException $e) {
            $this->assertStringContainsString('ANTHROPIC_API_KEY', $e->getMessage());
        }

        Http::assertNothingSent();
    }
}
