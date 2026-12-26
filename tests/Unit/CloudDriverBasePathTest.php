<?php
declare(strict_types=1);

namespace wise\attachment\tests\Unit;

use PHPUnit\Framework\TestCase;
use wise\attachment\driver\Alioss;
use wise\attachment\driver\Cos;
use wise\attachment\driver\Qiniu;

class CloudDriverBasePathTest extends TestCase
{
    public function testAliossUploadAndDeleteUseBasePathOnce(): void
    {
        $fake = new class {
            public ?string $uploadedKey = null;
            public ?string $deletedKey = null;

            public function uploadFile($bucket, $key, $localPath): bool
            {
                $this->uploadedKey = (string) $key;
                return true;
            }

            public function deleteObject($bucket, $key): bool
            {
                $this->deletedKey = (string) $key;
                return true;
            }
        };

        $driver = new class([
            'access_key' => 'k',
            'secret_key' => 's',
            'bucket'     => 'b',
            'endpoint'   => 'ep.example.com',
            'base_path'  => 'att',
            'use_ssl'    => true,
        ], $fake) extends Alioss {
            private $fakeClient;

            public function __construct(array $config, $fakeClient)
            {
                parent::__construct($config);
                $this->fakeClient = $fakeClient;
            }

            protected function getClient()
            {
                return $this->fakeClient;
            }
        };

        $tmp = tempnam(sys_get_temp_dir(), 'wa_bp_');
        file_put_contents($tmp, 'hello');

        try {
            $result = $driver->upload($tmp, '2025/a.jpg');

            $this->assertSame('2025/a.jpg', $result['path'], 'path 应保存相对对象名，不能含 base_path');
            $this->assertSame('https://b.ep.example.com/att/2025/a.jpg', $result['url']);
            $this->assertSame('att/2025/a.jpg', $fake->uploadedKey);

            $driver->delete('2025/a.jpg');
            $this->assertSame('att/2025/a.jpg', $fake->deletedKey, 'delete 应只拼接一次 base_path');
        } finally {
            @unlink($tmp);
        }
    }

    public function testQiniuAndCosUrlApplyBasePathOnce(): void
    {
        $qiniu = new Qiniu([
            'access_key' => 'k',
            'secret_key' => 's',
            'bucket'     => 'b',
            'domain'     => 'cdn.example.com',
            'base_path'  => 'att',
            'use_https'  => true,
        ]);
        $this->assertSame('https://cdn.example.com/att/a.jpg', $qiniu->url('a.jpg'));

        $cos = new Cos([
            'access_key' => 'k',
            'secret_key' => 's',
            'bucket'     => 'b',
            'region'     => 'ap-guangzhou',
            'base_path'  => 'att',
            'use_https'  => true,
            'domain'     => '',
        ]);
        $this->assertSame(
            'https://b.cos.ap-guangzhou.myqcloud.com/att/a.jpg',
            $cos->url('a.jpg')
        );
    }
}
