<?php

declare(strict_types=1);

namespace Tests\Feature;

use Catch\Exceptions\FailedException;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Common\Http\Controllers\UploadController;
use Modules\Common\Repository\Options\FileExts;
use Modules\Common\Repository\Options\ImageExts;
use Modules\Common\Support\Upload\Uses\ChunkUpload;
use Modules\Common\Support\Upload\Uses\LocalUpload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UploadContentTest extends TestCase
{
    private Application $app;

    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir() . '/catch-upload-' . bin2hex(random_bytes(12));
        $this->app = new Application($root);
        $this->app->useStoragePath($root . '/storage');
        $this->app->instance('files', new Filesystem());
        $this->app->instance('request', Request::create('/'));
        $this->app->instance('config', new Repository([
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'filesystems' => ['disks' => [
                'uploads' => ['driver' => 'local', 'root' => $root . '/storage/uploads'],
            ]],
        ]));
        Facade::setFacadeApplication($this->app);
        $this->app->register(CacheServiceProvider::class);
        $this->app->register(FilesystemServiceProvider::class);
        $this->app->boot();
    }

    protected function tearDown(): void
    {
        $this->app['files']->deleteDirectory($this->app->basePath());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Application::setInstance(null);
        parent::tearDown();
    }

    public static function activeExtensions(): array
    {
        return [['HTML'], ['htm'], ['Xhtml'], ['shtml'], ['Svg'], ['svgz'], ['xml'], ['xsl'], ['js']];
    }

    #[DataProvider('activeExtensions')]
    public function test_active_documents_cannot_be_enabled_by_settings(string $extension): void
    {
        $options = array_merge((new FileExts())->get(), (new ImageExts())->get());
        self::assertNotContains(strtolower($extension), array_column($options, 'value'));
        config(['upload.file_exts' => [$extension], 'upload.image_exts' => json_encode([$extension])]);

        foreach (['all', 'image'] as $type) {
            try {
                (new LocalUpload())->setType($type)
                    ->setUploadedFile(UploadedFile::fake()->createWithContent('test.' . $extension, 'sample'))
                    ->upload();
                self::fail('Unexpected active document');
            } catch (FailedException $e) {
                self::assertStringContainsString('不支持该上传文件类型', $e->getMessage());
            }
        }

        self::assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_disguised_content_is_rejected_before_storage(): void
    {
        foreach (['<html><body>sample</body></html>', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'] as $content) {
            try {
                (new LocalUpload())->setType('image')
                    ->setUploadedFile(UploadedFile::fake()->createWithContent('photo.jpg', $content))
                    ->upload();
                self::fail('Unexpected document published');
            } catch (FailedException $e) {
                self::assertStringContainsString('不支持该上传文件内容', $e->getMessage());
            }
        }
        self::assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_chunk_and_merge_both_check_the_final_extension(): void
    {
        config(['upload.file_exts' => ['html']]);
        foreach (['chunk', 'merge'] as $action) {
            try {
                (new ChunkUpload())->setParams([
                    'action' => $action, 'file_name' => 'page.HTML', 'file_hash' => hash('sha256', 'text'),
                    'chunk_hash' => md5('text'), 'chunk_index' => 0, 'total_chunks' => 1,
                    'total_size' => 4, 'chunk_size' => 4,
                ])->upload();
                self::fail('Unexpected active document');
            } catch (FailedException $e) {
                self::assertStringContainsString('不支持该上传文件类型', $e->getMessage());
            }
        }
    }

    public function test_merged_content_is_checked_before_publication(): void
    {
        $params = $this->storeParts(['<ht', 'ml><body>sample</body></html>']);
        try {
            (new ChunkUpload())->setParams($params + ['action' => 'merge'])->upload();
            self::fail('Unexpected merged document published');
        } catch (FailedException $e) {
            self::assertStringContainsString('不支持该上传文件内容', $e->getMessage());
        }
        self::assertSame([], Storage::disk('uploads')->allFiles());
    }

    public function test_normal_image_and_chunked_text_still_work(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $info = (new LocalUpload())->setType('image')
            ->setUploadedFile(UploadedFile::fake()->createWithContent('photo.PNG', $png))->upload();
        self::assertSame('image/png', $info['type']);
        self::assertSame($png, file_get_contents(storage_path((string) $info['path'])));

        $params = $this->storeParts(['Hello', ' world']);
        $merged = (new ChunkUpload())->setParams($params + ['action' => 'merge'])->upload();
        self::assertSame('Hello world', file_get_contents(storage_path((string) $merged['path'])));
        self::assertDirectoryDoesNotExist(storage_path('app/private/temp/chunks/' . $params['file_hash']));
    }

    public function test_direct_upload_rejects_active_names_before_requesting_credentials(): void
    {
        Http::preventStrayRequests();
        config(['upload.file_exts' => ['html', 'svg']]);
        foreach (['oss', 'cos', 'qiniu'] as $driver) {
            foreach (['file.HTML', 'image.svg', ''] as $filename) {
                try {
                    (new UploadController())->token(Request::create('/', 'GET', compact('driver', 'filename')));
                    self::fail('Unexpected upload credentials');
                } catch (FailedException $e) {
                    self::assertStringContainsString('上传文件', $e->getMessage());
                }
            }
        }
        Http::assertNothingSent();
    }

    public function test_cloud_tokens_only_cover_the_returned_object(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://sts.aliyuncs.com*' => Http::response(['Credentials' => ['SecurityToken' => 'fake']]),
            'https://sts.tencentcloudapi.com/*' => Http::response(['Response' => ['Credentials' => ['Token' => 'fake']]]),
        ]);
        config([
            'upload.oss' => [
                'access_key' => 'id', 'secret_key' => 'secret', 'bucket' => 'images',
                'role_arn' => 'role', 'region' => 'oss-cn-hangzhou',
            ],
            'upload.cos' => [
                'secret_id' => 'id', 'secret_key' => 'secret', 'bucket' => 'images-123',
                // 可选的 scheme 和 cdn 留空时不会写入系统配置。
                'region' => 'ap-guangzhou',
            ],
            'upload.qiniu' => [
                'access_key' => 'id', 'secret_key' => 'secret', 'bucket' => 'images', 'domain' => 'https://cdn.example.org',
            ],
        ]);

        $grant = fn (string $driver) => (new UploadController())->token(Request::create('/', 'GET', [
            'driver' => $driver, 'filename' => 'image.original.PNG',
        ]));
        $oss = $grant('oss');
        $cos = $grant('cos');
        $qiniu = $grant('qiniu');
        foreach ([$oss, $cos, $qiniu] as $token) {
            self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\.png\z/', $token['filename']);
        }

        Http::assertSentCount(2);
        Http::assertSent(function ($request) use ($oss) {
            if ($request->method() !== 'GET') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
            $rule = json_decode($params['Policy'], true, flags: JSON_THROW_ON_ERROR)['Statement'][0];

            return $rule['Resource'] === ['acs:oss:*:*:images/' . $oss['filename']]
                && $rule['Action'] === ['oss:PutObject'];
        });
        Http::assertSent(function ($request) use ($cos) {
            if ($request->method() !== 'POST') {
                return false;
            }
            parse_str($request->body(), $params);
            $rule = json_decode(urldecode($params['Policy']), true, flags: JSON_THROW_ON_ERROR)['statement'][0];

            return $rule['resource'] === ['qcs::cos:ap-guangzhou:uid/123:images-123/' . $cos['filename']];
        });
        $policy = explode(':', $qiniu['token'])[2];
        $scope = json_decode(base64_decode(strtr($policy, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR)['scope'];
        self::assertSame('images:' . $qiniu['filename'], $scope);
    }

    private function storeParts(array $parts): array
    {
        $content = implode('', $parts);
        $params = [
            'file_name' => 'report.txt', 'file_hash' => hash('sha256', $content),
            'total_chunks' => count($parts), 'total_size' => strlen($content),
        ];
        $before = Storage::disk('uploads')->allFiles();
        foreach ($parts as $index => $part) {
            (new ChunkUpload())->setUploadedFile(UploadedFile::fake()->createWithContent('chunk', $part))
                ->setParams($params + [
                    'action' => 'chunk', 'chunk_index' => $index, 'chunk_hash' => md5($part),
                    'chunk_size' => strlen($part),
                ])->upload();
        }
        self::assertSame($before, Storage::disk('uploads')->allFiles());

        return $params;
    }
}
