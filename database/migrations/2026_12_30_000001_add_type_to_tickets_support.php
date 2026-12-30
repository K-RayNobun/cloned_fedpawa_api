<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Type de demande support (« renseignement », « assistance », « facturation »,
 * « devis », « reclamation », « autre ») — permet au support d'identifier la
 * nature du ticket et d'accélérer le traitement. Les tickets existants et
 * les demandes sans type reçoivent « general ».
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tickets_support') && ! Schema::hasColumn('tickets_support', 'type')) {
            Schema::table('tickets_support', function (Blueprint $table) {
                $table->string('type', 40)->default('general')->after('sujet');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tickets_support') && Schema::hasColumn('tickets_support', 'type')) {
            Schema::table('tickets_support', function (Blueprint $table) {
                $table->dropColumn('type');
            });
        }
    }
};
