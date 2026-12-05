<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Les interrupteurs de sûreté (SAV_ENVOI_ACTIF, SAV_DEMO) restent FERMÉS pour
 * toute valeur qui n'est pas clairement « vrai ».
 *
 * Le cas d'origine : Coolify enregistre une variable « Literal » entre
 * guillemets. Si `'false'` arrive tel quel, un cast `(bool)` le lit comme vrai —
 * et la prod se mettrait à écrire aux clients.
 */
class DrapeauxSecuriteTest extends TestCase
{
    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> */
    private array $sauvegarde = [];

    protected function tearDown(): void
    {
        foreach ($this->sauvegarde as $cle => [$server, $env, $getenv]) {
            $server === null ? $_SERVER = array_diff_key($_SERVER, [$cle => 1]) : $_SERVER[$cle] = $server;
            $env === null ? $_ENV = array_diff_key($_ENV, [$cle => 1]) : $_ENV[$cle] = $env;
            putenv($getenv === false ? $cle : "{$cle}={$getenv}");
        }

        parent::tearDown();
    }

    /** Pose une variable d'environnement brute et relit config/sav.php. */
    private function configAvec(string $cle, string $valeur): array
    {
        $this->sauvegarde[$cle] ??= [$_SERVER[$cle] ?? null, $_ENV[$cle] ?? null, getenv($cle)];

        $_SERVER[$cle] = $_ENV[$cle] = $valeur;
        putenv("{$cle}={$valeur}");

        return require base_path('config/sav.php');
    }

    /** @return array<string, array{string, bool}> */
    public static function valeurs(): array
    {
        return [
            "'false' entre guillemets (Coolify)" => ["'false'", false],
            '"false" entre guillemets doubles' => ['"false"', false],
            'false' => ['false', false],
            'vide' => ['', false],
            'faute de frappe' => ['fasle', false],
            'en français' => ['non', false],
            '0' => ['0', false],
            'true' => ['true', true],
            "'true' entre guillemets" => ["'true'", true],
            '1' => ['1', true],
        ];
    }

    #[DataProvider('valeurs')]
    public function test_l_envoi_ne_s_ouvre_que_sur_une_valeur_clairement_vraie(string $brut, bool $attendu): void
    {
        $this->assertSame($attendu, $this->configAvec('SAV_ENVOI_ACTIF', $brut)['envoi_actif']);
    }

    #[DataProvider('valeurs')]
    public function test_le_mode_demo_ne_s_ouvre_que_sur_une_valeur_clairement_vraie(string $brut, bool $attendu): void
    {
        $this->assertSame($attendu, $this->configAvec('SAV_DEMO', $brut)['demo']['actif']);
    }
}
