<?php

namespace App\Services\Ia;

use Anthropic\Client as ClientAnthropic;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as Guzzle;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Le seul point qui parle au fournisseur IA (voir CLAUDE.md).
 *
 * Deux protocoles, choisis par `sav.ia.fournisseur` (SAV_IA_FOURNISSEUR) :
 *
 *  - **claude** : l'API Messages d'Anthropic, via le SDK officiel.
 *  - **openai** (défaut) : tout fournisseur **compatible OpenAI**
 *    (chat/completions) — OpenRouter, Groq, xAI Grok…
 *
 * L'extraction (OpenAiMailExtractor), le tri (TrieurDossier) et la rédaction du
 * brouillon Lift (RedacteurLift) passent tous par ici et ne voient qu'un texte
 * en retour : changer de fournisseur, c'est ne toucher que cette classe et la
 * config.
 */
final class ClientIa
{
    public const CLAUDE = 'claude';

    /**
     * Repli serveur d'Anthropic : si le modèle décline une demande pour raison
     * de sécurité (faux positif possible sur un mail client), l'API la rejoue
     * elle-même sur un autre modèle, dans le même appel.
     */
    private const BETA_REPLI = 'server-side-fallback-2026-07-01';

    public function __construct(private readonly HttpFactory $http) {}

    /** Une clé est-elle configurée ? (sinon l'IA est désactivée). */
    public function estConfigure(): bool
    {
        return filled(config('sav.ia.cle'));
    }

    /**
     * Envoie une conversation au modèle et renvoie le texte de sa réponse.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $extra  Champs supplémentaires du payload (ex. response_format).
     *                                       Propres au protocole OpenAI : ignorés par Claude.
     *
     * @throws ExtractionException en cas de clé absente, réseau, HTTP non-2xx, ou réponse vide.
     */
    public function completion(array $messages, array $extra = []): string
    {
        $cle = trim((string) config('sav.ia.cle'));

        if ($cle === '') {
            throw new ExtractionException(config('sav.ia.fournisseur') === self::CLAUDE
                ? 'Clé Claude absente (ANTHROPIC_API_KEY).'
                : 'Clé IA absente (SAV_IA_CLE / OPENROUTER_API_KEY / GROQ_API_KEY).');
        }

        return config('sav.ia.fournisseur') === self::CLAUDE
            ? $this->completionClaude($cle, $messages)
            : $this->completionCompatibleOpenAi($cle, $messages, $extra);
    }

    /**
     * Claude, via le SDK officiel d'Anthropic.
     *
     * Ce qui diffère du protocole OpenAI, et pourquoi :
     *  - les consignes système vont dans `system`, pas dans la conversation ;
     *  - **ni `temperature` ni `response_format`** : les modèles Claude récents
     *    refusent les réglages d'échantillonnage (HTTP 400), et le JSON est déjà
     *    exigé par le prompt et décodé de façon tolérante par les appelants ;
     *  - **les `max_tokens` des appelants sont ignorés** : ils ont été taillés
     *    pour des modèles qui répondent sans réfléchir. Claude raisonne avant de
     *    répondre, et ce raisonnement compte dans le plafond : 700 tokens
     *    couperaient le JSON en plein milieu. On facture les tokens produits,
     *    pas le plafond — un plafond large ne coûte rien de plus ;
     *  - la profondeur de réflexion se règle par l'effort (`sav.ia.claude.effort`).
     *
     * Le transport HTTP est celui de Laravel : `Http::fake()` intercepte donc
     * aussi les appels à Claude dans les tests, comme pour l'autre protocole.
     *
     * @param  list<array{role: string, content: string}>  $messages
     */
    private function completionClaude(string $cle, array $messages): string
    {
        $systeme = collect($messages)->where('role', 'system')->pluck('content')->implode("\n\n");
        $conversation = collect($messages)->where('role', '!=', 'system')->values()->all();

        try {
            $reponse = $this->claude($cle)->beta->messages->create(
                maxTokens: (int) config('sav.ia.claude.max_tokens', 16000),
                messages: $conversation,
                model: (string) config('sav.ia.claude.modele'),
                system: $systeme !== '' ? $systeme : null,
                outputConfig: ['effort' => (string) config('sav.ia.claude.effort', 'medium')],
                fallbacks: 'default',
                betas: [self::BETA_REPLI],
            );
        } catch (AuthenticationException $e) {
            throw new ExtractionException('Clé Claude refusée par Anthropic (ANTHROPIC_API_KEY).', previous: $e);
        } catch (PaymentRequiredException $e) {
            throw new ExtractionException('Crédit Anthropic épuisé : recharger le compte sur la console Claude.', previous: $e);
        } catch (RateLimitException $e) {
            throw new ExtractionException('Claude : limite de débit atteinte, le dossier sera repris au prochain passage.', previous: $e);
        } catch (APIStatusException $e) {
            throw new ExtractionException(
                "Claude a répondu HTTP {$e->status} : ".Str::limit((string) ($e->getAPIMessage() ?? $e->getMessage()), 300),
                previous: $e,
            );
        } catch (APIConnectionException $e) {
            throw new ExtractionException('Appel Claude impossible (réseau) : '.$e->getMessage(), previous: $e);
        } catch (Throwable $e) {
            throw new ExtractionException('Appel Claude impossible : '.$e->getMessage(), previous: $e);
        }

        Log::info('Appel Claude', [
            'modele' => $reponse->model,
            'tokens_entree' => $reponse->usage->inputTokens,
            'tokens_sortie' => $reponse->usage->outputTokens,
        ]);

        if ($reponse->stopReason === 'refusal') {
            throw new ExtractionException('Claude a décliné la demande'
                .($reponse->stopDetails?->category ? " ({$reponse->stopDetails->category})" : '').'.');
        }

        if ($reponse->stopReason === 'max_tokens') {
            throw new ExtractionException('Réponse Claude tronquée : augmenter SAV_CLAUDE_MAX_TOKENS.');
        }

        // Le contenu mêle des blocs de réflexion (vides par défaut) et de texte :
        // seul le texte nous intéresse.
        $texte = collect($reponse->content)
            ->filter(fn (object $bloc): bool => $bloc->type === 'text')
            ->map(fn (object $bloc): string => $bloc->text)
            ->implode('');

        if (trim($texte) === '') {
            throw new ExtractionException('Réponse Claude sans contenu.');
        }

        return $texte;
    }

    /**
     * Le client du SDK, construit à chaque appel : la clé et les réglages
     * viennent de la config (jamais de l'environnement lu en direct), et le
     * volume — quelques dizaines de dossiers par mois — ne justifie aucun cache.
     */
    private function claude(string $cle): ClientAnthropic
    {
        return new ClientAnthropic(
            apiKey: $cle,
            requestOptions: [
                // Guzzle monté sur la pile de Laravel (fakes et middlewares compris).
                'transporter' => new Guzzle([
                    'handler' => $this->http->buildHandlerStack(),
                    'timeout' => (int) config('sav.ia.claude.timeout', 90),
                    'connect_timeout' => 10,
                ]),
                // Contrairement au palier gratuit, un 429 de Claude est une
                // limite de débit passagère : le SDK peut re-tenter, avec délai.
                'maxRetries' => (int) config('sav.ia.claude.tentatives', 2),
            ],
        );
    }

    /**
     * Tout fournisseur compatible OpenAI (chat/completions).
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $extra
     */
    private function completionCompatibleOpenAi(string $cle, array $messages, array $extra): string
    {
        $charge = array_merge([
            'model' => (string) config('sav.ia.modele'),
            'max_tokens' => (int) config('sav.ia.max_tokens', 1024),
            // Déterministe : ni extraction ni brouillon n'ont besoin de créativité.
            'temperature' => 0,
            'messages' => $messages,
        ], $extra);

        try {
            $reponse = $this->http
                ->withHeaders($this->entetes($cle))
                ->timeout((int) config('sav.ia.timeout', 30))
                // On ne re-tente QUE sur une panne réseau ou un 5xx. Surtout pas
                // sur un 429 : le palier gratuit est plafonné (50 requêtes/jour),
                // re-tenter un quota épuisé le brûlerait deux fois pour rien.
                ->retry(2, 500, when: $this->reessayable(...), throw: false)
                ->post((string) config('sav.ia.url'), $charge);
        } catch (Throwable $e) {
            throw new ExtractionException('Appel IA impossible : '.$e->getMessage(), previous: $e);
        }

        if ($reponse->failed()) {
            throw new ExtractionException(
                "L'IA a répondu HTTP {$reponse->status()} : ".Str::limit((string) $reponse->body(), 300),
            );
        }

        return $this->contenu($reponse->json());
    }

    /**
     * Cette erreur mérite-t-elle une seconde tentative ?
     *
     * Oui pour une coupure réseau ou une panne serveur (5xx) — transitoires.
     * Non pour un 429 (quota gratuit épuisé) ni un 4xx (clé invalide, modèle
     * inconnu) : re-tenter ne ferait que consommer un appel de plus.
     */
    private function reessayable(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        return $e instanceof RequestException && (bool) $e->response?->serverError();
    }

    /** @return array<string, string> */
    private function entetes(string $cle): array
    {
        return [
            'Authorization' => 'Bearer '.$cle,
            'content-type' => 'application/json',
            // Attribution OpenRouter (ignorée ailleurs).
            'HTTP-Referer' => (string) config('sav.ia.app_url'),
            'X-Title' => (string) config('sav.ia.app_titre'),
        ];
    }

    /**
     * Extrait le texte de la réponse. Certains fournisseurs (OpenRouter) renvoient
     * un HTTP 200 avec un objet `error` : on le traite comme un échec.
     */
    private function contenu(mixed $json): string
    {
        if (! is_array($json)) {
            throw new ExtractionException('Réponse IA illisible.');
        }

        if (isset($json['error'])) {
            $message = is_array($json['error']) ? ($json['error']['message'] ?? 'erreur') : (string) $json['error'];
            throw new ExtractionException('Erreur IA : '.Str::limit((string) $message, 200));
        }

        $contenu = $json['choices'][0]['message']['content'] ?? null;

        if (! is_string($contenu) || trim($contenu) === '') {
            throw new ExtractionException('Réponse IA sans contenu (refus, ou modèle sans réponse).');
        }

        return $contenu;
    }
}
