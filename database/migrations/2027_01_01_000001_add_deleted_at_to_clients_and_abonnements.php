<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correction prod 2026-12-31 (#7-D-C) : AdminMailController::emailsDuSegment()
 * filtre avec whereNull('deleted_at') sur clients et abonnements — colonnes
 * qui n'existaient pas. SQLite interprète « deleted_at » quoté comme une
 * chaîne littérale → WHERE 'deleted_at' IS NULL → toujours faux → compteurs
 * de segments à 0 en silence (l'envoi par segment répondait « Segment vide »).
 * Ajout nullable non destructif (parité avec l'ALTER appliqué en production).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['clients', 'abonnements'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->timestamp('deleted_at')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['clients', 'abonnements'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('deleted_at');
                });
            }
        }
    }
};
