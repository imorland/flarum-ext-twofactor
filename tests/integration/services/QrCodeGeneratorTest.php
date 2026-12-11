<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration\services;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use IanM\TwoFactor\Services\QrCodeGenerator;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

class QrCodeGeneratorTest extends TestCase
{
    private const LOGO = 'twofactor-test-logo.png';

    private const URI = 'otpauth://totp/Forum:normal?secret=JBSWY3DPEHPK3PXP&issuer=Forum';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');
    }

    protected function tearDown(): void
    {
        $this->assets()->delete(self::LOGO);

        parent::tearDown();
    }

    #[Test]
    public function generates_a_png_of_the_configured_size()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', false);

        $png = $this->generator()->generate(self::URI);

        $size = getimagesizefromstring($png);
        $this->assertNotFalse($size);
        $this->assertEquals('image/png', $size['mime']);
        $this->assertEquals(320, $size[0]);
        $this->assertEquals(320, $size[1]);
    }

    #[Test]
    public function generates_a_png_data_uri()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', false);

        $uri = $this->generator()->generate(self::URI, true);

        $this->assertStringStartsWith('data:image/png;base64,', $uri);
        $this->assertNotFalse(getimagesizefromstring(base64_decode(substr($uri, strlen('data:image/png;base64,')))));
    }

    #[Test]
    public function places_the_logo_in_the_centre_when_enabled()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', true);
        $this->set('ianm_twofactor_logo_path', $this->storeRedLogo());

        $this->assertCentreIsRed($this->generator()->generate(self::URI));
    }

    #[Test]
    public function resizes_the_logo_to_the_configured_width()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', true);
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr_width', 150);
        $this->set('ianm_twofactor_logo_path', $this->storeRedLogo());

        $this->assertEqualsWithDelta(150, $this->redWidthThroughCentre($this->generator()->generate(self::URI)), 2);
    }

    #[Test]
    public function caps_the_logo_width()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', true);
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr_width', '99999999999999999999999');
        $this->set('ianm_twofactor_logo_path', $this->storeRedLogo());

        $this->assertEqualsWithDelta(200, $this->redWidthThroughCentre($this->generator()->generate(self::URI)), 2);
    }

    #[Test]
    public function falls_back_to_the_forum_logo()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', true);
        $this->set('logo_path', $this->storeRedLogo());

        $this->assertCentreIsRed($this->generator()->generate(self::URI));
    }

    #[Test]
    public function omits_the_logo_when_disabled()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', false);
        $this->set('ianm_twofactor_logo_path', $this->storeRedLogo());

        $this->assertCentreIsNotRed($this->generator()->generate(self::URI));
    }

    #[Test]
    public function still_generates_when_the_logo_file_is_missing()
    {
        $this->set('ianm-twofactor.admin.settings.forum_logo_qr', true);
        $this->set('ianm_twofactor_logo_path', 'missing-logo.png');

        $png = $this->generator()->generate(self::URI);

        $this->assertEquals(320, getimagesizefromstring($png)[0]);
        $this->assertCentreIsNotRed($png);
    }

    private function set(string $key, mixed $value): void
    {
        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set($key, $value);
    }

    private function generator(): QrCodeGenerator
    {
        return $this->app()->getContainer()->make(QrCodeGenerator::class);
    }

    private function storeRedLogo(): string
    {
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        $png = ob_get_clean();

        $this->assets()->put(self::LOGO, $png);

        return self::LOGO;
    }

    private function assets(): Filesystem
    {
        return $this->app()->getContainer()->make(Factory::class)->disk('flarum-assets');
    }

    private function redWidthThroughCentre(string $png): int
    {
        $image = imagecreatefromstring($png);
        $y = intdiv(imagesy($image), 2);
        $red = 0;

        for ($x = 0; $x < imagesx($image); $x++) {
            $c = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            $red += (int) ($c['red'] > 200 && $c['green'] < 50 && $c['blue'] < 50);
        }

        return $red;
    }

    private function centre(string $png): array
    {
        $image = imagecreatefromstring($png);

        return imagecolorsforindex($image, imagecolorat($image, intdiv(imagesx($image), 2), intdiv(imagesy($image), 2)));
    }

    private function assertCentreIsRed(string $png): void
    {
        $c = $this->centre($png);
        $this->assertTrue($c['red'] > 200 && $c['green'] < 50 && $c['blue'] < 50, 'Expected a red logo in the centre, got '.json_encode($c));
    }

    private function assertCentreIsNotRed(string $png): void
    {
        $c = $this->centre($png);
        $this->assertFalse($c['red'] > 200 && $c['green'] < 50 && $c['blue'] < 50, 'Expected no logo in the centre');
    }
}
