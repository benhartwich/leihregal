<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mehrere Exemplare teilen sich eine ISBN und unterscheiden sich in der
 * Exemplarnummer. Eindeutig ist deshalb erst beides zusammen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->unique(['isbn', 'copy_number']);
            $table->dropUnique('media_isbn_unique');
        });
    }

    /** Scheitert, solange mehrere Exemplare einer ISBN vorhanden sind. */
    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->unique('isbn');
            $table->dropUnique(['isbn', 'copy_number']);
        });
    }
};
