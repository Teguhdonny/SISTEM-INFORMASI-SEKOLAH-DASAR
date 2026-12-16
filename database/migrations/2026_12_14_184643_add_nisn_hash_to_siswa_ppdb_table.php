<?php

use App\Models\SiswaPpdb;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (new SiswaPpdb)->getTable();

        Schema::table($table, function (Blueprint $t) {
            $t->string('nisn_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        $table = (new SiswaPpdb)->getTable();

        Schema::table($table, function (Blueprint $t) {
            $t->dropIndex(['nisn_hash']);
            $t->dropColumn('nisn_hash');
        });
    }
};
