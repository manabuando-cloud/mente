<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 日常点検（スマホ入力）と、点検予定の手配（保守契約・都度依頼） */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->unsignedSmallInteger('check_interval_days')->nullable(); // 日常点検の間隔。null は対象外
        });

        Schema::create('check_items', function (Blueprint $table) {
            $table->id();
            $table->string('machine_id')->index();
            $table->string('label');
            $table->string('hint')->nullable();        // どこを見るか
            $table->string('type')->default('ok');     // ok: 異常なし/あり | number: 数値を読む
            $table->string('unit')->nullable();
            $table->decimal('min', 12, 3)->nullable(); // 正常範囲。外れたら自動で異常
            $table->decimal('max', 12, 3)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('active')->default(true);  // 外した項目も過去の結果のために残す
            $table->timestamps();
        });

        Schema::create('checks', function (Blueprint $table) {
            $table->id();
            $table->string('machine_id')->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('inspector');
            $table->unsignedInteger('seconds')->nullable(); // 画面を開いてから送るまで
            $table->boolean('via_qr')->default(false);      // 機械に貼ったQRから開いた
            $table->foreignId('photo_item_id')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamp('checked_at')->index();
            $table->timestamps();
        });

        Schema::create('check_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('check_id')->constrained()->cascadeOnDelete();
            $table->foreignId('check_item_id')->index();
            $table->decimal('value', 12, 3)->nullable();
            $table->boolean('ok');
            $table->text('comment')->nullable();
            $table->timestamp('resolved_at')->nullable(); // 異常を処理した日時
            $table->string('resolved_by')->nullable();
            $table->text('resolution')->nullable();
            $table->index(['ok', 'resolved_at']);
        });

        Schema::table('maintenance_plans', function (Blueprint $table) {
            $table->string('arrangement')->nullable();   // contract: 保守契約 | spot: 都度依頼 | self: 社内
            $table->date('contract_until')->nullable();  // 保守契約の満了日
            $table->date('booked_on')->nullable();       // 日程が決まっている次回の実施予定日
        });
    }

    public function down(): void
    {
        Schema::table('maintenance_plans', fn (Blueprint $t) => $t->dropColumn(['arrangement', 'contract_until', 'booked_on']));
        Schema::dropIfExists('check_results');
        Schema::dropIfExists('checks');
        Schema::dropIfExists('check_items');
        Schema::table('machines', fn (Blueprint $t) => $t->dropColumn('check_interval_days'));
    }
};
