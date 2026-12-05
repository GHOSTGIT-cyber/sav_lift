<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi du ticket Zendesk de Lift, lu dans leurs mails.
 *
 * Rétro-compatible : que des colonnes nullables. `statut_lift` existait déjà
 * (saisie libre) ; il reçoit désormais l'état lu dans l'objet de leurs mails
 * (App\Enums\EtatLift).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cas', function (Blueprint $table) {
            // Le titre que porte le ticket chez Lift (« Nicolas Alu Mast »).
            $table->string('titre_lift')->nullable()->after('ticket_lift');
            // Date du dernier changement d'état écrit par leur Zendesk.
            $table->timestamp('statut_lift_le')->nullable()->after('statut_lift');
            // Le point sur le fil Lift, en français, rédigé par l'IA…
            $table->text('point_lift')->nullable()->after('statut_lift_le');
            // … et ce que Lift attend de nous, s'ils attendent quelque chose.
            $table->text('lift_attend')->nullable()->after('point_lift');
            $table->timestamp('point_lift_le')->nullable()->after('lift_attend');
        });
    }

    public function down(): void
    {
        Schema::table('cas', function (Blueprint $table) {
            $table->dropColumn(['titre_lift', 'statut_lift_le', 'point_lift', 'lift_attend', 'point_lift_le']);
        });
    }
};
