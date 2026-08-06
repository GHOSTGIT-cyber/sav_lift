<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloc 4-ter — la nature de la demande (App\Enums\CategorieDossier).
 *
 * Additive et nullable, comme les précédentes : `null` signifie « personne n'a
 * tranché », et la catégorie est alors présumée (garantie si un ticket Lift
 * existe, atelier sinon). Les dossiers existants restent donc valides et
 * classés sans reprise de données.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cas', function (Blueprint $table) {
            $table->string('categorie')->nullable()->after('source');

            // Les cinq vues et les compteurs filtrent désormais dessus.
            $table->index(['categorie', 'statut']);
        });
    }

    public function down(): void
    {
        Schema::table('cas', function (Blueprint $table) {
            $table->dropIndex(['categorie', 'statut']);
            $table->dropColumn('categorie');
        });
    }
};
