<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 予防保全: 定期的に行う点検・交換の予定と、対応履歴に残った「やり残し」の処理状況 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_plans', function (Blueprint $table) {
            $table->id();
            $table->string('machine_id')->index();
            $table->string('title');                          // 定期点検 / チラーの水交換 など
            $table->string('kind')->default('custom');        // inspection: 履歴の点検記録から実施日が自動で進む | custom: 「実施した」で進める
            $table->unsignedSmallInteger('interval_months');
            $table->date('last_done_on')->nullable();         // 手で記録した最後の実施日
            $table->boolean('active')->default(true);         // false: 予定しない（提案にも出さない）
            $table->text('note')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });

        // 行が無い＝まだ誰も判断していない。対応履歴1件につき1行
        Schema::create('follow_ups', function (Blueprint $table) {
            $table->id();
            $table->string('trouble_case_id')->unique();
            $table->string('status');                         // planned: 期日を決めた | done: 済んだ | dismissed: 対応不要
            $table->date('due_on')->nullable();
            $table->text('note')->nullable();
            $table->string('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('follow_ups');
        Schema::dropIfExists('maintenance_plans');
    }
};
