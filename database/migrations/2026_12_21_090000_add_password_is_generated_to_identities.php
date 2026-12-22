<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca a identidade cuja senha o sistema gerou e ninguém conhece: a de quem nasceu pelo Google ou
 * pela Apple. É o que faz "Minha conta" e o app oferecerem "Criar senha" em vez de pedir uma senha
 * atual que a pessoa nunca teve.
 *
 * Sem backfill de propósito: nas contas de antes, quem nasceu pelo provedor e quem só o vinculou
 * depois são iguais no banco. `false` as deixa na tela de troca, que também oferece o link por
 * e-mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identities', function (Blueprint $table) {
            $table->boolean('password_is_generated')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('identities', function (Blueprint $table) {
            $table->dropColumn('password_is_generated');
        });
    }
};
