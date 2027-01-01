<?php

namespace Tests\Feature;

use App\Services\Drive\DriveClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as HttpResponse;
use Tests\TestCase;
use Throwable;

class TestDriveCommandTest extends TestCase
{
    private string $keyPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyPath = tempnam(sys_get_temp_dir(), 'key');
        $this->writeKey(['client_id' => '1234567890', 'client_email' => 'navi@example.iam.gserviceaccount.com', 'private_key' => 'SECRET-KEY']);
        config([
            'navi.drive.credentials' => $this->keyPath, 'navi.drive.use_adc' => false, 'navi.drive.impersonate' => 'taro@example.com',
            'navi.drive.root_folder_id' => 'root', 'navi.drive.site_folders' => ['本社' => 'site-honsha'], 'navi.drive.vendor_folder_id' => null,
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->keyPath);
        parent::tearDown();
    }

    public function test_reports_folder_counts(): void
    {
        $this->fakeDrive()->folder('root', 'site-honsha', '本社')->folder('site-honsha', 'mf-1', 'M1_Model');

        $this->artisan('navi:test-drive')
            ->expectsOutputToContain('1234567890')
            ->expectsOutputToContain('共有ルート: OK（1件）')
            ->expectsOutputToContain('本社: OK（1件）')
            ->doesntExpectOutputToContain('SECRET-KEY')
            ->assertSuccessful();
    }

    public function test_explains_unauthorized_client(): void
    {
        $this->driveThrows($this->tokenError(401, ['error' => 'unauthorized_client', 'error_description' => 'Client is unauthorized to retrieve access tokens using this method']));

        $this->artisan('navi:test-drive')
            ->expectsOutputToContain('ドメイン全体の委任')
            ->expectsOutputToContain('クライアント ID: 1234567890')
            ->expectsOutputToContain('https://www.googleapis.com/auth/drive.readonly')
            ->assertFailed();
    }

    public function test_explains_unknown_impersonated_user(): void
    {
        $this->driveThrows($this->tokenError(400, ['error' => 'invalid_grant', 'error_description' => 'Invalid email or User ID']));

        $this->artisan('navi:test-drive')->expectsOutputToContain('taro@example.com）が見つかりません')->assertFailed();
    }

    public function test_explains_disabled_api_and_missing_folder(): void
    {
        $this->driveThrows(new RequestException(new HttpResponse(new Response(403, [], '{"error":{"errors":[{"reason":"accessNotConfigured"}]}}'))));
        $this->artisan('navi:test-drive')->expectsOutputToContain('Google Drive API が有効になっていません')->assertFailed();

        $this->driveThrows(new RequestException(new HttpResponse(new Response(404, [], '{}'))));
        $this->artisan('navi:test-drive')
            ->expectsOutputToContain('フォルダ root が無いか、taro@example.com に閲覧権限がありません')
            ->expectsOutputToContain('フォルダ site-honsha が無いか')
            ->assertFailed();
    }

    public function test_detects_missing_or_wrong_key_file(): void
    {
        $this->writeKey(['web' => ['client_id' => 'oauth']]);
        $this->artisan('navi:test-drive')->expectsOutputToContain('鍵ファイルの中身が正しくありません')->assertFailed();

        config(['navi.drive.credentials' => '/nonexistent.json']);
        $this->artisan('navi:test-drive')->expectsOutputToContain('鍵ファイルがありません')->assertFailed();
    }

    private function writeKey(array $key): void
    {
        file_put_contents($this->keyPath, json_encode($key));
    }

    private function tokenError(int $status, array $body): ClientException
    {
        return new ClientException('error', new Request('POST', 'https://oauth2.googleapis.com/token'), new Response($status, [], json_encode($body)));
    }

    private function driveThrows(Throwable $e): void
    {
        $this->mock(DriveClient::class)->shouldReceive('listChildren')->andThrow($e);
    }
}
