<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A categoria do motivo da supressão, nos dois lados (laudo e OS) e nas duas trilhas.
 *
 * O motivo já era gravado, em texto livre, e texto livre não é legível por código: a lacuna que a
 * supressão deixa no histórico precisa ser tratada conforme a razão — registro lançado no chassi
 * errado nunca foi daquele carro e não deixa lacuna; fraude confirmada e exigência legal deixam.
 * Ver App\Enums\SuppressionCategory.
 *
 * Nullable, e **sem backfill**: as supressões anteriores não têm categoria, e deduzir uma lendo o
 * texto que alguém digitou inventaria a classificação de um ato que já aconteceu. Null é "não
 * classificado" e é tratado como lacuna (a resposta conservadora), não como chassi errado.
 *
 * A coluna entra nas quatro tabelas de uma vez porque as duas trilhas são escritas iguais de
 * propósito: é o que impede uma de ganhar coluna que a outra não tem
 * (database/migrations/2026_11_26_120000_create_visibility_event_tables.php).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_inspections', function (Blueprint $table) {
            $table->string('hidden_reason_category', 32)->nullable();
        });

        Schema::table('maintenances', function (Blueprint $table) {
            $table->string('hidden_reason_category', 32)->nullable();
        });

        Schema::table('inspection_visibility_events', function (Blueprint $table) {
            $table->string('reason_category', 32)->nullable();
        });

        Schema::table('maintenance_visibility_events', function (Blueprint $table) {
            $table->string('reason_category', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_visibility_events', function (Blueprint $table) {
            $table->dropColumn('reason_category');
        });

        Schema::table('inspection_visibility_events', function (Blueprint $table) {
            $table->dropColumn('reason_category');
        });

        Schema::table('maintenances', function (Blueprint $table) {
            $table->dropColumn('hidden_reason_category');
        });

        Schema::table('vehicle_inspections', function (Blueprint $table) {
            $table->dropColumn('hidden_reason_category');
        });
    }
};
