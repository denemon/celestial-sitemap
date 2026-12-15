<?php

declare(strict_types=1);

require_once __DIR__ . '/TestCase.php';

use CelestialSitemap\Admin\ConflictDetector;

final class ConflictDetectorTest extends CelestialSitemap_TestCase
{
    public function test_detects_nothing_in_clean_environment(): void
    {
        $detector = new ConflictDetector();

        // 競合 SEO プラグインが何も有効でない素の環境では空配列が返る。
        $this->assertSame([], $this->invokePrivateMethod($detector, 'detectConflicts'));
    }

    public function test_does_not_flag_google_site_kit(): void
    {
        if (! defined('GOOGLESITEKIT_VERSION')) {
            define('GOOGLESITEKIT_VERSION', '1.140.0');
        }

        $detector = new ConflictDetector();
        $detected = $this->invokePrivateMethod($detector, 'detectConflicts');

        // Google Site Kit does not emit competing canonical/robots tags and must not trigger warnings.
        $this->assertNotContains('Google Site Kit', $detected);
    }

    public function test_notice_can_be_dismissed_per_user_via_nonce(): void
    {
        if (! defined('WPSEO_VERSION')) {
            define('WPSEO_VERSION', '23.0');
        }

        $detector = new ConflictDetector();
        $detected = $this->invokePrivateMethod($detector, 'detectConflicts');
        $this->assertContains('Yoast SEO', $detected);

        ob_start();
        $detector->maybeShowNotice();
        $initialHtml = (string) ob_get_clean();
        $this->assertStringContainsString('Yoast SEO', $initialHtml);
        $this->assertStringContainsString('is-dismissible', $initialHtml);

        $hash = md5(implode('|', $detected));
        $_GET = [
            'cel_dismiss_conflicts' => $hash,
            '_wpnonce'              => 'nonce-cel_dismiss_conflicts',
        ];
        $detector->handleDismiss();

        ob_start();
        $detector->maybeShowNotice();
        $afterDismiss = (string) ob_get_clean();
        $this->assertSame('', $afterDismiss);
    }
}
