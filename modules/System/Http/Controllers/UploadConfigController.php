<?php

declare(strict_types=1);

namespace Modules\System\Http\Controllers;

use Catch\Base\CatchController as Controller;
use Catch\Exceptions\FailedException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Modules\System\Models\SystemConfig;
use Modules\System\Support\Configure;

class UploadConfigController extends Controller
{
    private const PUBLIC_FIELDS = [
        'local' => [],
        'oss' => ['prefix', 'bucket', 'region', 'role_arn', 'end_point', 'is_cname'],
        'cos' => ['region', 'app_id', 'bucket', 'timeout', 'connect_timeout', 'cdn', 'scheme'],
        'qiniu' => ['bucket', 'domain'],
    ];

    private const CREDENTIALS = [
        'local' => [],
        'oss' => ['access_key', 'secret_key'],
        'cos' => ['secret_id', 'secret_key'],
        'qiniu' => ['access_key', 'secret_key'],
    ];

    public function __construct(
        protected readonly SystemConfig $model
    ) {
    }

    public function store(Request $request)
    {
        $driver = $this->driver($request->input('driver'));
        $values = $request->only(self::PUBLIC_FIELDS[$driver]);
        foreach (self::CREDENTIALS[$driver] as $field) {
            // 密钥只接受请求体中的新值。未输入时保留已保存的值。
            $value = $request->isJson() ? $request->json($field) : $request->post($field);
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            if (! is_string($value) || preg_match('/\A\*+\z/', trim($value))) {
                throw new FailedException('请提供有效的密钥或留空');
            }
            $values[$field] = $value;
        }

        $config = Configure::parse('upload', $request->only(['file_exts', 'image_exts', 'limit_size']));
        $config = array_merge($config, Configure::parse("upload.$driver", $values));
        $config['upload.driver'] = $driver;

        return $this->model->storeBy($config);
    }

    public function show($driver = null): array
    {
        $driver = $this->driver($driver ?? (config('upload.driver') ?: 'local'));
        $values = (array) config("upload.$driver", []);
        $configured = [];
        foreach (self::CREDENTIALS[$driver] as $field) {
            $configured[$field] = filled($values[$field] ?? null);
        }

        return [
            'driver' => $driver,
            'limit_size' => (int) config('upload.limit_size', 1),
            'file_exts' => config('upload.file_exts'),
            'image_exts' => config('upload.image_exts'),
            'config' => Arr::only($values, self::PUBLIC_FIELDS[$driver]),
            'configured' => $configured,
        ];
    }

    private function driver(mixed $driver): string
    {
        if (! is_string($driver) || ! isset(self::PUBLIC_FIELDS[$driver])) {
            throw new FailedException('请选择有效的上传驱动');
        }

        return $driver;
    }
}
