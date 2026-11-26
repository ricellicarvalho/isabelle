<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nfse_service_codes', function (Blueprint $table) {
            $table->string('item_lista_servico', 10)->nullable()->comment('Item LC 116/2003 no cadastro legado')->change();
            $table->decimal('aliquota', 5, 2)->nullable()->default(null)->comment('Alíquota de ISS no cadastro legado')->change();
        });
    }

    public function down(): void
    {
        throw new LogicException('Preserve os serviços cadastrados e seus mapeamentos fiscais.');
    }
};
