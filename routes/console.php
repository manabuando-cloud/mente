<?php

use Illuminate\Support\Facades\Schedule;

// 旧: dailyReportSync（毎日深夜2時台）。承認は画面上の「取込レビュー」で行うので promote は不要。
Schedule::command('navi:auto sync-machines')->dailyAt('02:00')->timezone('Asia/Tokyo')->withoutOverlapping();
Schedule::command('navi:auto ingest')->dailyAt('02:10')->timezone('Asia/Tokyo')->withoutOverlapping();
Schedule::command('navi:auto ingest-vendor')->dailyAt('02:40')->timezone('Asia/Tokyo')->withoutOverlapping();
Schedule::command('navi:backup')->dailyAt('01:30')->timezone('Asia/Tokyo')->withoutOverlapping();
Schedule::command('navi:auto link-reports')->dailyAt('03:10')->timezone('Asia/Tokyo')->withoutOverlapping();
// 点検の期限とやり残しを週に1回 Slack に知らせる
Schedule::command('navi:maintenance-digest')->weeklyOn(1, '08:20')->timezone('Asia/Tokyo')->withoutOverlapping();
// 日常点検の古い写真を消す
Schedule::command('navi:prune-check-photos')->dailyAt('03:40')->timezone('Asia/Tokyo')->withoutOverlapping();
// 上の処理の結果を見て、問題があれば Slack に知らせる
Schedule::command('navi:health')->dailyAt('04:00')->timezone('Asia/Tokyo')->withoutOverlapping();
