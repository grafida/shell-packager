<?php

/**
 * Grafida Shell — packaging tooling.
 *
 * @copyright Copyright (c) 2026 Nicholas K. Dionysopoulos
 * @license   MIT; see LICENSE
 */

declare(strict_types=1);

namespace Grafida\ShellPackager\Tests;

use Grafida\ShellPackager\Config;
use Grafida\ShellPackager\Linux\LinuxTarball;
use Grafida\ShellPackager\PackagerException;
use PHPUnit\Framework\TestCase;

/** The manifest's `notifications`: the desktop entry says the app sends them, and only then. */
final class NotificationsTest extends TestCase
{
    private static function desktop(Config $config, ?string $source = null): string
    {
        return LinuxTarball::desktopEntry($source ?? (string) file_get_contents(Fixture::APP . '/app.desktop'), $config);
    }

    public function testNoNotificationsLeavesTheDesktopEntryAsItWas(): void
    {
        $config = Fixture::config();
        self::assertFalse($config->notifications);

        // What 0.7.0 wrote for the fixture's app.desktop, byte for byte.
        self::assertSame(
            "[Desktop Entry]\nType=Application\nName=Packager Test\nComment=A fixture\nExec=test-app\nIcon=test.packager.app\nCategories=Utility;\nStartupWMClass=test.packager.app\n\n[Desktop Action New]\nName=New\nExec=whatever --new\n",
            self::desktop($config)
        );
    }

    public function testNotificationsAddTheGnomeKey(): void
    {
        foreach ([new \stdClass(), ['sound' => false], ['sound' => true]] as $notifications) {
            $config = Fixture::config(manifest: ['notifications' => $notifications]);
            self::assertTrue($config->notifications);

            $entry = self::desktop($config);
            self::assertSame(1, substr_count($entry, 'X-GNOME-UsesNotifications=true'));
            self::assertStringContainsString("\nX-GNOME-UsesNotifications=true\n\n[Desktop Action New]\n", $entry, 'inside [Desktop Entry]');
        }
    }

    public function testAnAppsOwnValueIsOverridden(): void
    {
        $source = "[Desktop Entry]\nType=Application\nName=X\nX-GNOME-UsesNotifications=false\nExec=whatever\n";
        $entry  = self::desktop(Fixture::config(manifest: ['notifications' => new \stdClass()]), $source);

        self::assertSame(1, substr_count($entry, 'X-GNOME-UsesNotifications='));
        self::assertStringContainsString("\nX-GNOME-UsesNotifications=true\n", $entry);

        // Without `notifications` the app's own value is its own.
        self::assertStringContainsString('X-GNOME-UsesNotifications=false', self::desktop(Fixture::config(), $source));
    }

    public function testNotificationsDoNotTouchDeepLinks(): void
    {
        $config = Fixture::config(manifest: ['notifications' => new \stdClass(), 'deepLinks' => ['schemes' => ['testscheme']]]);
        $entry  = self::desktop($config);

        self::assertStringContainsString("\nExec=test-app %u\n", $entry);
        self::assertStringContainsString('X-GNOME-UsesNotifications=true', $entry);
        self::assertSame(['testscheme'], $config->deepLinkSchemes);
    }

    public function testUnknownMembersAreRefused(): void
    {
        foreach ([['sounds' => true], ['sound' => true, 'volume' => 3], ['Sound' => false]] as $bad) {
            try {
                Fixture::config(manifest: ['notifications' => $bad]);
                self::fail('accepted ' . json_encode($bad));
            } catch (PackagerException $e) {
                self::assertStringContainsString('notifications has no member', $e->getMessage());
            }
        }
    }

    public function testMalformedNotificationsAreRefused(): void
    {
        foreach ([true, 'yes', [1], ['sound' => 'loud']] as $bad) {
            try {
                Fixture::config(manifest: ['notifications' => $bad]);
                self::fail('accepted ' . json_encode($bad));
            } catch (PackagerException $e) {
                self::assertStringContainsString('notifications must be an object', $e->getMessage());
            }
        }
    }
}
