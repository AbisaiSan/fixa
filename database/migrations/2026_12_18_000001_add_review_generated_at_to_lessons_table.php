<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Marca a revisão como feita nesta rodada, para a fila não repeti-la
        // (e gastar IA de novo) quando uma etapa seguinte falha e o job tenta outra vez.
        Schema::table('lessons', function (Blueprint $table) {
            $table->timestamp('review_generated_at')->nullable()->after('word_count');
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('review_generated_at');
        });
    }
};
