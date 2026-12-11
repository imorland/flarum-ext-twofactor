<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Services;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Builder\BuilderInterface;
use Endroid\QrCode\Color\Color;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Factory;
use Psr\Log\LoggerInterface;

class QrCodeGenerator
{
    protected Cloud $assetsFilesystem;

    public function __construct(protected SettingsRepositoryInterface $settings, Factory $filesystemFactory, protected LoggerInterface $logger)
    {
        $this->assetsFilesystem = $filesystemFactory->disk('flarum-assets');
    }

    /**
     * Generate a PNG QR code, as raw bytes or a data URI.
     */
    public function generate(string $text, bool $asDataUri = false): string
    {
        $builder = $this->buildQrOptions($text);

        try {
            $result = $builder->build(...$this->logoOptions());
        } catch (\Exception $e) {
            $this->logger->error('[ianm/twofactor] Could not add logo to QR code: '.$e->getMessage());
            $result = $builder->build();
        }

        if ($asDataUri) {
            return $result->getDataUri();
        }

        return $result->getString();
    }

    protected function buildQrOptions(string $text): BuilderInterface
    {
        return new Builder(
            writer: new Writer\PngWriter(),
            data: $text,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Quartile,
            size: 300,
            margin: 10,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            backgroundColor: new Color(255, 255, 255, 1),
        );
    }

    /**
     * @return array{logoPath?: string, logoResizeToWidth?: int, logoPunchoutBackground?: bool}
     */
    protected function logoOptions(): array
    {
        if (! $this->settings->get('ianm-twofactor.admin.settings.forum_logo_qr')) {
            return [];
        }

        $logoPath = $this->settings->get('ianm_twofactor_logo_path') ?? $this->settings->get('logo_path');

        if (! $logoPath) {
            return [];
        }

        try {
            // Try to get the local filesystem path first (for local storage)
            $localPath = $this->assetsFilesystem->path($logoPath);

            // Check if file exists locally
            if (file_exists($localPath)) {
                $source = $localPath;
            } else {
                // For remote storage (S3, etc.), read the file content
                $source = $this->logoDataUri($logoPath);
            }
        } catch (\Exception) {
            // If local path doesn't work (remote storage), read file content
            try {
                $source = $this->logoDataUri($logoPath);
            } catch (\Exception $e) {
                // Log and continue without logo
                $this->logger->warning('[ianm/twofactor] Could not load logo for QR code: '.$e->getMessage());

                return [];
            }
        }

        if ($source === null) {
            $this->logger->warning("[ianm/twofactor] Could not load logo for QR code: $logoPath not found");

            return [];
        }

        // The admin UI's maximum, enforced here too: GD's punchout work grows with the square of the width.
        $width = (int) ($this->settings->get('ianm-twofactor.admin.settings.forum_logo_qr_width') ?? 100);

        return [
            'logoPath' => $source,
            'logoResizeToWidth' => max(1, min($width, 200)),
            'logoPunchoutBackground' => true,
        ];
    }

    /**
     * Flarum's disks don't throw on a missing file: get() returns null.
     */
    protected function logoDataUri(string $logoPath): ?string
    {
        $content = $this->assetsFilesystem->get($logoPath);

        return $content === null ? null : 'data:image/png;base64,'.base64_encode($content);
    }

    protected function getLogoUrl(): ?string
    {
        $logoPath = $this->settings->get('ianm_twofactor_logo_path') ?? $this->settings->get('logo_path');

        return $logoPath ? $this->getAssetUrl($logoPath) : null;
    }

    public function getAssetUrl(string $assetPath): string
    {
        return $this->assetsFilesystem->url($assetPath);
    }
}
