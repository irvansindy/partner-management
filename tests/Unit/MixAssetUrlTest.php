<?php

namespace Tests\Unit;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Mix;
use PHPUnit\Framework\TestCase;

class MixAssetUrlTest extends TestCase
{
    public function test_mix_asset_urls_follow_the_application_path(): void
    {
        $this->assertMixUrls('http://localhost:8084', null, '');
        $this->assertMixUrls('https://example.test/', null, '');
        $this->assertMixUrls('https://example.test/partner-management/', null, '/partner-management');
        $this->assertMixUrls('https://example.test/apps/partner-management', null, '/apps/partner-management');
    }

    public function test_explicit_mix_asset_url_overrides_the_application_path(): void
    {
        $this->assertMixUrls('https://example.test/partner-management', 'https://assets.example.test/pm/', 'https://assets.example.test/pm');
        $this->assertMixUrls('https://example.test/partner-management', '', '');
    }

    private function assertMixUrls(string $appUrl, ?string $mixUrl, string $expectedPrefix): void
    {
        $root = dirname(__DIR__, 2);
        $originalContainer = Container::getInstance();
        $originalEnv = $_ENV;
        $originalServer = $_SERVER;
        $originalProcess = [
            'APP_URL' => getenv('APP_URL'),
            'MIX_ASSET_URL' => getenv('MIX_ASSET_URL'),
        ];

        try {
            foreach (['APP_URL' => $appUrl, 'MIX_ASSET_URL' => $mixUrl] as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key], $_SERVER[$key]);
                    putenv($key);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                    putenv($key.'='.$value);
                }
            }

            $config = require $root.'/config/app.php';
            $this->assertSame($expectedPrefix, $config['mix_url']);

            // Exercise the real Laravel Mix implementation without booting providers.
            $container = new Container();
            $container->instance('config', new Repository(['app' => $config]));
            $container->instance('path.public', $root.'/public');
            Container::setInstance($container);

            $manifest = json_decode(file_get_contents($root.'/public/mix-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $mix = new Mix();

            foreach (['/js/app.js', '/css/app.css'] as $asset) {
                $this->assertArrayHasKey($asset, $manifest);
                $this->assertSame($expectedPrefix.$manifest[$asset], (string) $mix($asset));
            }
        } finally {
            Container::setInstance($originalContainer);
            $_ENV = $originalEnv;
            $_SERVER = $originalServer;
            foreach ($originalProcess as $key => $value) {
                putenv($value === false ? $key : $key.'='.$value);
            }
        }
    }
}
