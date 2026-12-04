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
use Grafida\ShellPackager\Filesystem;
use Grafida\ShellPackager\Linux\LinuxTarball;
use Grafida\ShellPackager\Macos\InfoPlist;
use Grafida\ShellPackager\PackagerException;
use PHPUnit\Framework\TestCase;

/** The manifest's `deepLinks`: the Info.plist and the desktop entry follow it, and only it. */
final class DeepLinksTest extends TestCase
{
    /** @param array<string, mixed> $infoPlist */
    private static function withLinks(mixed $schemes = ['testscheme'], array $infoPlist = []): Config
    {
        return self::config(['deepLinks' => ['schemes' => $schemes]], $infoPlist);
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $infoPlist
     */
    private static function config(array $manifest, array $infoPlist = []): Config
    {
        $data = json_decode(Filesystem::read(Fixture::APP . '/shell-package.json'), true);
        \assert(\is_array($data));
        $suffix = bin2hex(random_bytes(4));
        $base   = json_decode(Filesystem::read(Fixture::APP . '/shell.json'), true);
        \assert(\is_array($base));
        Filesystem::write(Fixture::APP . "/shell.test-{$suffix}.json", (string) json_encode(array_replace($base, $manifest)));
        $data['manifest'] = "shell.test-{$suffix}.json";
        $data['macos']    = ['infoPlist' => $infoPlist];
        Filesystem::write(Fixture::APP . "/shell-package.test-{$suffix}.json", (string) json_encode($data));

        try {
            return Config::load(Fixture::APP . "/shell-package.test-{$suffix}.json");
        } finally {
            unlink(Fixture::APP . "/shell-package.test-{$suffix}.json");
            unlink(Fixture::APP . "/shell.test-{$suffix}.json");
        }
    }

    private static function desktop(Config $config): string
    {
        return LinuxTarball::desktopEntry((string) file_get_contents(Fixture::APP . '/app.desktop'), $config);
    }

    public function testNoDeepLinksLeavesEverythingAsItWas(): void
    {
        $config = Fixture::config();
        self::assertSame([], $config->deepLinkSchemes);

        $entry = self::desktop($config);
        self::assertStringContainsString("\nExec=test-app\n", $entry);
        self::assertStringNotContainsString('MimeType', $entry);

        $script = LinuxTarball::installer($config);
        self::assertStringNotContainsString('xdg-mime', $script);
        self::assertStringNotContainsString('DEEPLINKS', $script);
        self::assertStringNotContainsString('%u', $script);
        self::assertStringContainsString("\nrefresh\n\necho \"\$TITLE: installed for the current user.\"\n", $script);
        self::assertMatchesRegularExpression('/\\\\"\|" "\$APP_DIR\/\$APP_ID\.desktop" > "\$tmp"\n/', $script);

        self::assertArrayNotHasKey('CFBundleURLTypes', InfoPlist::build($config, '1.0', false));
    }

    public function testNoDeepLinksStillLetsTheAppSetItsOwnUrlTypes(): void
    {
        $own   = [['CFBundleURLName' => 'x', 'CFBundleURLSchemes' => ['other']]];
        $plist = InfoPlist::build(self::config([], ['CFBundleURLTypes' => $own]), '1.0', false);

        self::assertSame($own, $plist['CFBundleURLTypes']);
    }

    public function testTheInfoPlistRegistersTheSchemes(): void
    {
        $config = self::withLinks(['testscheme', 'other-scheme']);
        $plist  = InfoPlist::build($config, '1.0', false);

        self::assertSame(
            [['CFBundleURLName' => 'test.packager.app', 'CFBundleURLSchemes' => ['testscheme', 'other-scheme']]],
            $plist['CFBundleURLTypes']
        );

        $xml = InfoPlist::xml($plist);
        self::assertStringContainsString("<key>CFBundleURLSchemes</key>\n", $xml);
        self::assertStringContainsString('<string>testscheme</string>', $xml);
        self::assertStringContainsString('<string>other-scheme</string>', $xml);
    }

    public function testAConflictingInfoPlistEntryIsRefused(): void
    {
        $config = self::withLinks(['testscheme'], ['CFBundleURLTypes' => []]);

        $this->expectException(PackagerException::class);
        $this->expectExceptionMessage('macos.infoPlist sets CFBundleURLTypes, which the packager computes');
        InfoPlist::build($config, '1.0', false);
    }

    public function testTheDesktopEntryTakesTheUrlAndClaimsTheSchemes(): void
    {
        $entry = self::desktop(self::withLinks(['testscheme', 'other-scheme']));

        self::assertStringContainsString("\nExec=test-app %u\n", $entry);
        self::assertStringContainsString("\nMimeType=x-scheme-handler/testscheme;x-scheme-handler/other-scheme;\n", $entry);
        // The action's own Exec is the app's.
        self::assertStringContainsString("[Desktop Action New]\nName=New\nExec=whatever --new\n", $entry);
        self::assertSame(1, substr_count($entry, 'MimeType='));
    }

    public function testTheAppsOwnMimeTypesStay(): void
    {
        $config = self::withLinks(['testscheme']);
        $entry  = LinuxTarball::desktopEntry("[Desktop Entry]\nName=A\nMimeType=text/plain;x-scheme-handler/testscheme;\n", $config);

        self::assertStringContainsString("\nMimeType=text/plain;x-scheme-handler/testscheme;\n", $entry);
        self::assertSame(1, substr_count($entry, 'MimeType='));

        $entry = LinuxTarball::desktopEntry("[Desktop Entry]\nName=A\nMimeType=text/plain\n", $config);
        self::assertStringContainsString("\nMimeType=text/plain;x-scheme-handler/testscheme;\n", $entry);
    }

    public function testTheInstallerKeepsTheFieldCodeAndSetsTheDefaultHandler(): void
    {
        $script = LinuxTarball::installer(self::withLinks(['testscheme', 'other-scheme']));

        self::assertMatchesRegularExpression('/\\\\" %u\|" "\$APP_DIR\/\$APP_ID\.desktop" > "\$tmp"\n/', $script);
        self::assertStringContainsString("SCHEMES='testscheme other-scheme'\n", $script);
        self::assertStringContainsString('xdg-mime default "$APP_ID.desktop" "x-scheme-handler/$scheme"', $script);
        self::assertStringNotContainsString('@', preg_replace('/^#.*$/m', '', $script) ?? '');
        self::assertStringNotContainsString('DEEPLINKS', $script);
    }

    public function testTheInstalledScriptIsValidShell(): void
    {
        $dir = Filesystem::tempDir('deeplinks-sh');

        try {
            foreach ([Fixture::config(), self::withLinks()] as $i => $config) {
                Filesystem::write("{$dir}/install{$i}.sh", LinuxTarball::installer($config));
                exec('sh -n ' . escapeshellarg("{$dir}/install{$i}.sh") . ' 2>&1', $output, $status);
                self::assertSame(0, $status, implode("\n", $output));
            }
        } finally {
            Filesystem::remove($dir);
        }
    }

    public function testTheInstallerRunsAndWritesTheEntryWithTheFieldCode(): void
    {
        $dir = Filesystem::tempDir('deeplinks-run');

        try {
            $config = self::withLinks();
            $app    = "{$dir}/app dir";
            mkdir($app);
            $app = (string) realpath($app);
            Filesystem::write("{$app}/install.sh", LinuxTarball::installer($config));
            Filesystem::write("{$app}/test.packager.app.desktop", self::desktop($config));
            Filesystem::write("{$app}/test-app", "#!/bin/sh\n");
            chmod("{$app}/test-app", 0o755);
            $home = "{$dir}/home";
            mkdir($home);

            exec('cd ' . escapeshellarg($app) . ' && PATH=/usr/bin:/bin HOME=' . escapeshellarg($home) . ' XDG_DATA_HOME=' . escapeshellarg("{$home}/data") . ' sh ./install.sh 2>&1', $output, $status);
            self::assertSame(0, $status, implode("\n", $output));

            $entry = (string) file_get_contents("{$home}/data/applications/test.packager.app.desktop");
            self::assertStringContainsString("\nExec=\"{$app}/test-app\" %u\n", $entry);
            self::assertStringContainsString("\nMimeType=x-scheme-handler/testscheme;\n", $entry);
        } finally {
            Filesystem::remove($dir);
        }
    }

    public function testBadSchemesAreRefused(): void
    {
        foreach ([[], 'testscheme', ['Test'], ['a'], ['http'], ['file'], ['shell'], ['x y'], ['ok', 'ok'], [7], [['x']]] as $schemes) {
            try {
                self::withLinks($schemes);
                self::fail('accepted ' . json_encode($schemes));
            } catch (PackagerException $e) {
                self::assertStringContainsString('deepLinks.schemes', $e->getMessage());
            }
        }

        try {
            self::config(['deepLinks' => 'testscheme']);
            self::fail('accepted a string');
        } catch (PackagerException $e) {
            self::assertStringContainsString('deepLinks.schemes', $e->getMessage());
        }
    }
}
