<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Motivo classificado, status HTTP e duração de cada chamada, para achar
        // padrões de falha (ADR 0008). Só metadados, nunca conteúdo (IAS-04).
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->string('error_reason', 30)->nullable()->after('outcome');
            $table->unsignedSmallInteger('http_status')->nullable()->after('error_reason');
            $table->unsignedInteger('duration_ms')->nullable()->after('http_status');
        });
    }

    public function down(): void
    {
        Schema::table('ai_calls', function (Blueprint $table) {
            $table->dropColumn(['error_reason', 'http_status', 'duration_ms']);
        });
    }
};
