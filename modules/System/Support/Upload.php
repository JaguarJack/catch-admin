<?php

namespace Modules\System\Support;

use Catch\Exceptions\FailedException;
use Catch\Support\Oss\Ali;
use Catch\Support\Oss\Cos;
use Catch\Support\Oss\QiNiu;

class Upload
{
    public function ossToken(string $filename): array
    {
        $config = config('upload.oss');

        $oss = new Ali(
            $config['access_key'],
            $config['secret_key'],
            $config['bucket'],
            $config['role_arn'],
            'roleArn',
            $config['region'],
            1024 * 1024 * 100
        );

        $token = $this->objectToken($oss, $filename);

        if (empty($token)) {
            throw new FailedException('Oss 获取临时token失败');
        }

        $credentials = $token['Credentials'];
        $credentials['region'] = $config['region'];
        $credentials['bucket'] = $config['bucket'];
        $credentials['endpoint'] = $config['end_point'] ?? '';
        $credentials['cname'] = (bool) ($config['is_cname'] ?? false);

        return $credentials;
    }

    public function cosToken(string $filename): array
    {
        $config = config('upload.cos');
        $cos = new Cos(
            $config['secret_id'],
            $config['secret_key'],
            $config['bucket'],
            $config['region'],
            $config['scheme'] ?? 'https',
            $config['cdn'] ?? ''
        );

        $token = $this->objectToken($cos, $filename);

        $token['bucket'] = $config['bucket'];
        $token['region'] = $config['region'];
        $token['start_time'] = time();

        return $token;
    }

    private function objectToken(Ali|Cos $provider, string $filename): array
    {
        if (! method_exists($provider, 'tokenForObject')) {
            throw new FailedException('请升级 catchadmin/core 以支持单文件上传授权');
        }

        return $provider->tokenForObject($filename);
    }

    public function qiniuToken(string $filename): array
    {
        $config = config('upload.qiniu');
        $qiniu = new QiNiu($config['access_key'], $config['secret_key'], $config['bucket'] . ':' . $filename);

        return [
            'token' => $qiniu->token(),
            'filename' => $filename,
            'url' => $config['domain'] . '/' . $filename,
        ];
    }
}
