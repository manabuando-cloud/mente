# 設備トラブルナビ — 開発メモ

Laravel 13 + Inertia 3 + React 19 (TypeScript) + Tailwind 4。旧GAS版の仕様・経緯は `docs/gas-handoff.md`。

## 構成
- ドメイン: `app/Models`（`Machine`, `TroubleCase`, `CasePhoto`, `CaseRating`, `Consultation`, `ProcessedReportFile`）
- 対応履歴と「確認待ち」は同じ `trouble_cases` テーブル。`review_status`（published/pending/rejected）で区別し、画面・集計は `published()` スコープを使う
- 外部連携は `app/Services`: `Gemini/GeminiClient`（429 は `GeminiQuotaExceededException`）、`SlackNotifier`、`Drive/DriveClient`（本番 `GoogleDriveClient`、テスト `FakeDriveClient`）
- 画面は `resources/js/Pages`、対応履歴カードは `Components/CaseCard.tsx` に集約。props の形は `app/Http/Presenters/CasePresenter.php` と `resources/js/types.ts` を揃える
- Drive連携の結果（曖昧リスト・見積候補）は Cache に保存し、`/drive` 画面で人が確定する（`ReportLinker`, `QuoteSuggester`）
- 取込レビュー（`/review`）は、同じ機械・同じ日の正式な履歴があるものを重複の可能性として示す。まとめて承認したときの Slack は1通だけ
- 予防保全（`/maintenance`）は `MaintenancePlanner` が履歴から毎回計算する（点検の期限・やり残し・再発）。DB に持つのは人が決めたことだけ（`maintenance_plans`, `follow_ups`）。文面の判定は `App\Support\CaseText`（実データの書き方に合わせた規則。変えるときは `MaintenanceTest` に例を足す）。同じ部品の交換記録が少なく寿命の予測はできないので、しない
- 日常点検（`/checks`）は「今の点検（ホワイトボードに記入）があてにならない」（ユーザー談）ことへの対策が目的。**「すべて異常なし」ボタンや前回値の自動入力は付けない**、入力画面に正常範囲や前回の値を出さない、写真の項目は毎日変える（`CheckMonitor::photoItem`）。早すぎる入力などの手がかりは管理者にだけ見せる。`/checks/board` はホワイトボードの代わりの掲示画面。点検の写真は `check-photos/`（バックアップ対象外・90日で削除）
- 停止日数 `days` は小数可（1日=8時間）。0 は「止まらなかった」、null は「不明」で意味が違う。集計を出すときは入力率も一緒に出す（未入力が多い）
- 機種の表示順は「機種名（型式） + 機械番号」で統一（ユーザー要望）

## 本番
- 社内の Windows PC（KLHVS05、物理PC）の WSL2 + Docker で稼働（`deploy/windows/`、手順は `docs/deploy-windows.md`、操作は `deploy/windows/navi.sh`）。公開URLは ngrok、DB は SQLite（WAL）、バックアップは `navi:backup`。課金なしが前提。反映は `navi.sh update`（マイグレーションも自動で走る）
- 仮想化が使えない PC 向けに、Windows へ直接入れる版（`deploy/windows-native/`、PHP + Caddy + WinSW、`docs/deploy-windows-native.md`）も残してある
  - `.ps1` は PowerShell 5.1 で文字化けしないよう **BOM 付き UTF-8・CRLF**。生成する `.env` / Caddyfile は BOM なし
  - `app\storage` と `public\storage` は `data` へのジャンクション。**ジャンクションを `Remove-Item -Recurse` で消すとリンク先まで消える**ので `cmd /c rmdir` を使う
- 代替: Cloud Run（`deploy/cloudrun/`。キューワーカーは置かず `QUEUE_CONNECTION=sync`、毎日の処理は `navi:daily`）
- ログインは `NAVI_AUTH_MODE=google`（会社の Google Workspace アカウントだけ。管理者は `NAVI_ADMIN_EMAILS`）。`open`（名前だけ・管理者パスコード）も残してある。`User::isAdmin()` で判定
- Google の戻り先URLの設定は相対（`/auth/google/callback`）。`GoogleLoginController::google()` で開いたURL（localhost / ngrok の公開URL）に合わせた絶対URLにする（新しい Socialite は相対だと APP_URL 基準になるため）。プロキシ越しは TrustProxies で https になる
- Drive がつながらないときは `navi:test-drive`（鍵・委任・フォルダ権限の切り分け）

## 注意
- 旧スプレッドシート由来の値は必ず `App\Support\LegacyValue` で正規化する（日付・全角数字の自動変換問題）。PendingCases は途中から見出しと値の列がずれている（`ImportLegacyData::fixShiftedColumns`）
- 外部 HTTP はテストで `Http::preventStrayRequests()` 済み。Gemini/Slack は `Http::fake`、Drive は `$this->fakeDrive()`
- Slack Webhook URL をコードにハードコードしない

## チェック
`php artisan test` / `./vendor/bin/pint --test` / `npx tsc --noEmit` / `npm run build`
