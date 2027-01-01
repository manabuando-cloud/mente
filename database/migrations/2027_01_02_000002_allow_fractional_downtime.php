<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 停止日数を「半日」「2時間」でも入れられるようにする（0 は止まらなかった、空欄は不明） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trouble_cases', fn (Blueprint $t) => $t->decimal('days', 7, 2)->nullable()->change());
    }

    public function down(): void
    {
        Schema::table('trouble_cases', fn (Blueprint $t) => $t->unsignedInteger('days')->nullable()->change());
    }
};
