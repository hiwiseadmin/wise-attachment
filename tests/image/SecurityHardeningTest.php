<?php

declare(strict_types=1);

namespace wise\image\tests;

use PHPUnit\Framework\TestCase;
use wise\image\driver\GdDriver;
use wise\image\ImageManager;

class SecurityHardeningTest extends TestCase
{
    /** @var string[] */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
        foreach (glob(sys_get_temp_dir() . '/wise_img_sec_*') ?: [] as $dir) {
            if (is_dir($dir)) {
                $it = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($it as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($dir);
            }
        }
    }

    /**
     * 构造仅有 PNG 签名 + IHDR 的超大尺寸文件（不写入像素数据）
     */
    private function makeHugePngHeader(int $width = 100000, int $height = 100000): string
    {
        $ihdr = 'IHDR' . pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $png  = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr));

        $path = tempnam(sys_get_temp_dir(), 'wa_bomb_') . '.png';
        file_put_contents($path, $png);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function testGdDriverRejectsOversizeImageBeforeDecode(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD 扩展不可用');
        }

        $path   = $this->makeHugePngHeader(20000, 20000);
        $driver = new GdDriver(['max_width' => 100, 'max_height' => 100]);

        $this->expectException(\wise\image\exception\ImageException::class);
        $this->expectExceptionMessage('超过最大限制');

        $driver->open($path);
    }

    public function testImageManagerPreflightRejectsImageBombBeforeDecode(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD 扩展不可用');
        }

        $path    = $this->makeHugePngHeader(20000, 20000);
        $manager = new ImageManager([
            'driver'   => 'gd',
            'security' => ['max_width' => 100, 'max_height' => 100],
        ]);

        $this->expectException(\wise\image\exception\ImageException::class);
        $this->expectExceptionMessage('超过最大限制');

        $manager->open($path)->output('png');
    }

    public function testMakeRejectsOversizeCanvas(): void
    {
        $manager = new ImageManager([
            'driver'   => 'gd',
            'security' => ['max_width' => 100, 'max_height' => 100],
        ]);

        $this->expectException(\wise\image\exception\ImageException::class);
        $this->expectExceptionMessage('超过最大限制');

        $manager->make(200, 200);
    }

    public function testSignatureEnabledWithoutSecretFailsClosed(): void
    {
        $manager = new ImageManager([
            'driver'   => 'gd',
            'security' => [
                'signature' => ['enabled' => true, 'secret' => '', 'timeout' => 3600],
            ],
        ]);

        $this->expectException(\wise\image\exception\ImageException::class);

        $manager->make(10, 10)->execute();
    }

    public function testSecurityChecksRunBeforeCacheHit(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD 扩展不可用');
        }

        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wise_img_sec_' . bin2hex(random_bytes(4));
        @mkdir($base, 0775, true);
        $source = $base . '/a.png';
        $cacheDir = $base . '/cache';
        $img = imagecreatetruecolor(10, 10);
        imagepng($img, $source);
        imagedestroy($img);
        $this->tempFiles[] = $source;

        $config = [
            'driver'   => 'gd',
            'cache'    => ['driver' => 'file', 'path' => $cacheDir, 'ttl' => 3600, 'prefix' => 'sec:'],
            'security' => [
                'ip_blacklist' => ['enabled' => true, 'ips' => ['203.0.113.0/24']],
            ],
        ];

        $allowed = new ImageManager($config);
        $allowed->setRequest($this->fakeRequest('8.8.8.8'));
        $first = $allowed->open($source)->width(5)->output('png');
        $this->assertNotSame('', $first, '首次请求（缓存未命中）应正常输出');

        $blocked = new ImageManager($config);
        $blocked->setRequest($this->fakeRequest('203.0.113.5'));

        $this->expectException(\wise\image\exception\ImageException::class);
        $blocked->open($source)->width(5)->output('png');
    }

    private function fakeRequest(string $ip): \think\Request
    {
        return new class($ip) extends \think\Request {
            private string $fakeIp;

            public function __construct(string $ip)
            {
                $this->fakeIp = $ip;
            }

            public function ip(): string
            {
                return $this->fakeIp;
            }

            public function server(string $name = '', string $default = '')
            {
                return $default;
            }

            public function get(string|array|bool $name = '', $default = null, string|array|null $filter = '')
            {
                return [];
            }

            public function pathinfo(): string
            {
                return 'image/a.png';
            }
        };
    }
}
