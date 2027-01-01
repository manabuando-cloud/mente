<?php

namespace App\Console\Commands;

use App\Services\Drive\DriveClient;
use App\Services\Drive\GoogleDriveClient;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

class TestDrive extends Command
{
    protected $signature = 'navi:test-drive';

    protected $description = 'Google Drive の鍵・委任の設定と、報告書フォルダが読めるかを確認する（読み取りのみ）';

    public function handle(DriveClient $drive): int
    {
        $path = config('navi.drive.credentials');
        $impersonate = config('navi.drive.impersonate') ?: null;
        $key = null;

        if ($path && is_file($path)) {
            $key = json_decode((string) file_get_contents($path), true);
            if (! is_array($key) || empty($key['client_id']) || empty($key['client_email']) || empty($key['private_key'])) {
                $this->error("鍵ファイルの中身が正しくありません: {$path}");
                $this->line('サービスアカウントの「鍵 → 新しい鍵を作成 → JSON」でダウンロードしたファイルを置いてください（OAuth クライアントの JSON とは別物です）。');

                return self::FAILURE;
            }
            $this->line("サービスアカウント: {$key['client_email']}");
            $this->line("クライアント ID   : {$key['client_id']}");
            $this->line('読み取るユーザー  : '.($impersonate ?? '（委任なし。サービスアカウント自身）'));
        } elseif (config('navi.drive.use_adc')) {
            $this->line('実行環境のサービスアカウント（ADC）を使います');
        } else {
            $this->error($path ? "鍵ファイルがありません: {$path}" : '鍵ファイルの場所（GOOGLE_APPLICATION_CREDENTIALS）が設定されていません');

            return self::FAILURE;
        }

        $folders = array_filter([
            '共有ルート' => config('navi.drive.root_folder_id'),
            ...config('navi.drive.site_folders'),
            '業者別フォルダ' => config('navi.drive.vendor_folder_id'),
        ]);
        $ok = true;
        foreach ($folders as $label => $id) {
            try {
                $count = count($drive->listChildren($id));
            } catch (Throwable $e) {
                $ok = false;
                $this->error("{$label}: 読めません");
                // フォルダ単位の「見つからない」以外は、どのフォルダでも同じ結果になるので打ち切る
                if ($e instanceof RequestException && $e->response->status() === 404) {
                    $this->line("  フォルダ {$id} が無いか、".($impersonate ?? $key['client_email'] ?? 'サービスアカウント').' に閲覧権限がありません。');

                    continue;
                }
                $this->explain($e, $key, $impersonate);

                break;
            }
            $count > 0
                ? $this->info("{$label}: OK（{$count}件）")
                : $this->warn("{$label}: 0件（空のフォルダか、閲覧権限がありません）");
        }
        if ($ok) {
            $this->info('Drive に接続できました。次は navi:sync-drive-machines --dry-run で機械フォルダの対応を確認してください。');
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /** 原因と直し方を表示する */
    private function explain(Throwable $e, ?array $key, ?string $impersonate): void
    {
        // トークン取得は google/auth（Guzzle）、API 呼び出しは Laravel の HTTP クライアントで例外の型が違う
        $detail = match (true) {
            $e instanceof RequestException => $e->response->body(),
            method_exists($e, 'getResponse') && $e->getResponse() => (string) $e->getResponse()->getBody(),
            default => $e->getMessage(),
        };

        if (str_contains($detail, 'unauthorized_client')) {
            $this->line('  原因: 管理コンソールの「ドメイン全体の委任」が、この鍵に対して有効になっていません。');
            $this->line('  https://admin.google.com → セキュリティ → アクセスとデータ管理 → API の制御 → ドメイン全体の委任を管理 で、次のとおり登録してください:');
            $this->line('    クライアント ID: '.($key['client_id'] ?? '（鍵ファイルの client_id）'));
            $this->line('    OAuth スコープ : '.GoogleDriveClient::SCOPE);
            $this->line('  登録済みで両方とも一致している場合は、反映待ちです（数分〜最大24時間）。時間をおいて再実行してください。');
        } elseif (str_contains($detail, 'Invalid email or User ID')) {
            $this->line("  原因: NAVI_DRIVE_IMPERSONATE のユーザー（{$impersonate}）が見つかりません。メールアドレスの綴りを確認してください（グループのアドレスは使えません）。");
        } elseif (str_contains($detail, 'Invalid JWT Signature') || str_contains($detail, 'account not found')) {
            $this->line('  原因: 鍵が削除・無効化されています。サービスアカウントで新しい鍵（JSON）を作って置き換えてください。');
        } elseif (str_contains($detail, 'Invalid JWT')) {
            $this->line('  原因: PC の時計がずれている可能性があります。日付と時刻を合わせてください。');
        } elseif (str_contains($detail, 'accessNotConfigured') || str_contains($detail, 'SERVICE_DISABLED')) {
            $this->line('  原因: Google Cloud のプロジェクトで Google Drive API が有効になっていません。「APIとサービス → ライブラリ」で有効にしてください。');
        } elseif ($e instanceof ConnectException || $e instanceof ConnectionException) {
            $this->line('  原因: Google に接続できません。インターネット接続を確認してください。');
        }
        $this->line('  詳細: '.mb_strimwidth(trim(preg_replace('/\s+/', ' ', $detail)), 0, 500, '…'));
    }
}
