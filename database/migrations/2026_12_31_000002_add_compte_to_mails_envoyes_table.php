<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Compte d'expédition des mails admin (mandat 2026-12-31) :
 * la boîte /admin/mails permet de basculer entre deux comptes —
 *   1 = Administrateur (contact@fedpawa.com, adresse From globale) ;
 *   2 = Support (support@fedpawa.com, config mail.compte_support).
 * Chaque mail envoyé est tracé avec le compte utilisé ; l'onglet
 * « Envoyés » et le marquage « tout lu » filtrent par compte actif.
 * Les mails existants restent rattachés au compte 1 (administrateur).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mails_envoyes') && ! Schema::hasColumn('mails_envoyes', 'compte')) {
            Schema::table('mails_envoyes', function (Blueprint $table) {
                $table->unsignedTinyInteger('compte')->default(1)->after('expediteur');
                $table->index('compte');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mails_envoyes') && Schema::hasColumn('mails_envoyes', 'compte')) {
            Schema::table('mails_envoyes', function (Blueprint $table) {
                $table->dropIndex(['compte']);
                $table->dropColumn('compte');
            });
        }
    }
};
