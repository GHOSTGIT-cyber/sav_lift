<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tous les destinataires d'un message, pas seulement le premier.
 *
 * L'équipe répond aux clients depuis ses propres boîtes en mettant sav@ **en
 * copie**. Le vrai client est alors dans le `To:` — ou dans le `Cc:`, à côté de
 * nous. Jusqu'ici l'outil ne gardait que la première adresse du `To:` et
 * ignorait le `Cc:` : il ne pouvait donc pas savoir à qui son collègue écrivait,
 * et le dossier restait sans client.
 *
 * Une colonne unique, en clair, séparée par des virgules : on n'a jamais besoin
 * de requêter un destinataire précis, seulement de relire la liste pour y
 * trouver le premier qui ne soit ni de la maison ni de chez Lift.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->text('participants')->nullable()->after('to_email');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('participants');
        });
    }
};
