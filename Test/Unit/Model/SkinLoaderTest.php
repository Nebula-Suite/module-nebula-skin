<?php

declare(strict_types=1);

namespace Nebula\Skin\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Skin\Model\Contrast;
use Nebula\Skin\Model\SkinLoader;
use Nebula\Skin\Model\Source\SkinList;

/**
 * Skin presets, discovered by scanning every module for
 * `view/adminhtml/nebula/skin/*.json` and emitted as inline CSS custom
 * properties.
 *
 * This runs on every admin page render, so the interesting cases are the ones
 * where a file is wrong rather than the ones where it is right. A malformed
 * skin in any installed module must not take the admin down, and an unknown
 * active skin must fall back to Slate rather than emit a broken rule — the
 * difference between "the theme looks default" and "the theme looks destroyed".
 *
 * Written against real files in a temp directory, because the discovery is
 * `glob()` and stubbing that away would leave the actual scan untested.
 */
class SkinLoaderTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/nebula-skin-test-' . getmypid();
        $this->removeTree($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }

    /** Writes a skin file into a fake module and returns nothing. */
    private function writeSkin(string $module, string $file, string $contents): void
    {
        $dir = $this->root . '/' . $module . '/view/adminhtml/nebula/skin';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($dir . '/' . $file, $contents);
    }

    /** @param list<string> $modules */
    private function loader(array $modules, ?string $activeSkin = null): SkinLoader
    {
        $moduleList = $this->createStub(ModuleListInterface::class);
        $moduleList->method('getNames')->willReturn($modules);

        $root = $this->root;
        $dirReader = $this->createStub(ModuleDirReader::class);
        $dirReader->method('getModuleDir')->willReturnCallback(
            static fn (string $type, string $module): string => $root . '/' . $module
        );

        $scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturn($activeSkin);

        return new SkinLoader(new Json(), $scopeConfig, $dirReader, $moduleList, new Contrast());
    }

    /** Props Builder writes one declaration per line; the assertions read the rule as one string. */
    private function compact(string $css): string
    {
        $css = (string) preg_replace('/\s*([{};:])\s*/', '$1', trim($css));

        return str_replace(';}', '}', $css);
    }

    public function testASkinIsDiscoveredAndKeyedById(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean","label":"Ocean","colors":{"--c":"#001"}}');

        $skins = $this->loader(['Vendor_One'])->getAvailableSkins();

        $this->assertSame(['ocean'], array_keys($skins));
        $this->assertSame('Ocean', $skins['ocean']['label']);
    }

    public function testSkinsAreCollectedAcrossEveryModule(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean"}');
        $this->writeSkin('Vendor_Two', 'forest.json', '{"id":"forest"}');

        $this->assertSame(
            ['ocean', 'forest'],
            array_keys($this->loader(['Vendor_One', 'Vendor_Two'])->getAvailableSkins())
        );
    }

    /** A skin with no label still has to render in the config select. */
    public function testAMissingLabelFallsBackToTheId(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean"}');

        $this->assertSame('Ocean', $this->loader(['Vendor_One'])->getAvailableSkins()['ocean']['label']);
    }

    /**
     * The id is the key, so a file without one cannot be selected or looked up.
     * Skipping it is right; letting it through would put a null-keyed entry in
     * the option list.
     */
    public function testASkinWithNoIdIsSkipped(): void
    {
        $this->writeSkin('Vendor_One', 'broken.json', '{"label":"No id"}');
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean"}');

        $this->assertSame(['ocean'], array_keys($this->loader(['Vendor_One'])->getAvailableSkins()));
    }

    /**
     * The case that decides whether one bad file in one module breaks every
     * admin page: malformed JSON must be stepped over, not thrown.
     */
    public function testMalformedJsonIsSkippedAndTheRestStillLoad(): void
    {
        $this->writeSkin('Vendor_One', 'broken.json', '{not json at all');
        $this->writeSkin('Vendor_Two', 'ocean.json', '{"id":"ocean"}');

        $this->assertSame(
            ['ocean'],
            array_keys($this->loader(['Vendor_One', 'Vendor_Two'])->getAvailableSkins())
        );
    }

    public function testAnEmptyFileIsSkipped(): void
    {
        $this->writeSkin('Vendor_One', 'empty.json', '');

        $this->assertSame([], $this->loader(['Vendor_One'])->getAvailableSkins());
    }

    public function testAModuleWithNoSkinDirectoryIsNotAnError(): void
    {
        $this->assertSame([], $this->loader(['Vendor_Nothing'])->getAvailableSkins());
    }

    public function testTheScanRunsOnlyOnce(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean"}');
        $loader = $this->loader(['Vendor_One']);
        $loader->getAvailableSkins();

        $this->writeSkin('Vendor_One', 'later.json', '{"id":"later"}');

        $this->assertSame(['ocean'], array_keys($loader->getAvailableSkins()), 'memoised per request');
    }

    // ------------------------------------------------------------------ CSS

    public function testTheDefaultSkinIsSlateWhenNothingIsConfigured(): void
    {
        $this->assertSame('slate', $this->loader([])->getActiveSkinId());
    }

    public function testTheConfiguredSkinWins(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean"}');

        $this->assertSame('ocean', $this->loader(['Vendor_One'], 'ocean')->getActiveSkinId());
    }

    /** A saved id whose module is gone, such as a skin from the separate skins package. */
    public function testASavedSkinNoModuleShipsFallsBackToSlate(): void
    {
        $this->writeSkin('Vendor_One', 'slate.json', '{"id":"slate","colors":{"--c":"#475569"}}');

        $loader = $this->loader(['Vendor_One'], 'dracula');

        $this->assertSame('slate', $loader->getActiveSkinId());
        $this->assertSame(':root{--c:#475569}', $this->compact($loader->getInlineCss()));
    }

    /**
     * Every CSS-bearing section is emitted into `:root`. If one were dropped
     * the admin would render with half a skin applied, which reads as a broken
     * theme rather than a missing one.
     */
    public function testEverySectionContributesToTheRootBlock(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'colors' => ['--color-a' => '#001'],
            'density' => ['--space' => '4px'],
            'shadows' => ['--shadow' => 'none'],
            'transitions' => ['--speed' => '1ms'],
            'accessibility' => ['--ok' => 'green'],
            'custom' => ['--mine' => '2'],
        ], JSON_THROW_ON_ERROR));

        $css = $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss());

        $this->assertStringStartsWith(':root{', $css);
        foreach (['--color-a:#001', '--space:4px', '--shadow:none', '--speed:1ms', '--ok:green', '--mine:2'] as $decl) {
            $this->assertStringContainsString($decl, $css);
        }
    }

    /** `dark` is a separate block, not merged into `:root`. */
    public function testDarkOverridesGoIntoTheirOwnBlock(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean","colors":{"--c":"#fff"},"dark":{"--c":"#000"}}');

        $css = $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss());

        $this->assertSame(':root{--c:#fff}.dark{--c:#000}', $css);
    }

    /**
     * An active skin that no module ships, with no Slate to fall back to either.
     * Returning nothing leaves the built stylesheet's own defaults in place;
     * emitting an empty or partial rule would override them with nothing.
     */
    public function testAnUnknownActiveSkinWithoutSlateProducesNoCss(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean","colors":{"--c":"#fff"}}');

        $this->assertSame('', $this->compact($this->loader(['Vendor_One'], 'missing')->getInlineCss()));
    }

    /**
     * The foreground is emitted beside the fill, per mode, so a skin author picks one colour and
     * gets the readable pair. Light and dark are separate blocks and separate decisions: Slate
     * fills with #475569 in light, where white reads, and #64748b in dark, where it still does.
     */
    public function testTheForegroundIsComputedFromTheFillInEachMode(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'custom' => ['--nebula-button-primary-bg' => '#475569'],
            'dark' => ['--nebula-button-primary-bg' => '#ffaa00'],
        ], JSON_THROW_ON_ERROR));

        $css = $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss());

        // #475569 carries white at 7.58:1; #ffaa00 carries it at 1.91:1 and takes the ink instead.
        $this->assertStringContainsString(':root{--nebula-button-primary-bg:#475569;--nebula-on-primary:#ffffff;--nebula-primary-fill-hover:#3e4b5c}', $css);
        $this->assertStringContainsString('.dark{--nebula-button-primary-bg:#ffaa00;--nebula-on-primary:#111827;--nebula-primary-fill-hover:#ffb41f}', $css);
    }

    /**
     * Warning and error fills carry their own foreground, computed from their own colour: the
     * primary one says nothing about an amber or a bright orange (#15).
     */
    public function testWarningAndErrorGetTheirOwnForeground(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'custom' => [
                '--nebula-button-primary-bg' => '#475569',
                '--nebula-color-warning' => '#ff7f00',
                '--nebula-color-error-solid' => '#b91c1c',
            ],
            'dark' => ['--nebula-color-warning' => '#b45309'],
        ], JSON_THROW_ON_ERROR));

        $css = $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss());

        $this->assertStringContainsString('--nebula-on-warning:#111827', $css);
        $this->assertStringContainsString('--nebula-on-error:#ffffff', $css);
        $this->assertStringContainsString('.dark{--nebula-color-warning:#b45309;--nebula-on-warning:#ffffff}', $css);
    }

    /**
     * Every bundled skin, in both modes, reads at AA on its warning and error fills with the
     * foreground the loader emits. The dark block inherits the light fill and foreground when it
     * states no fill of its own.
     *
     * @param string $file
     */
    #[DataProvider('bundledSkins')]
    public function testEveryBundledSkinsWarningAndErrorTextClearsAa(string $file): void
    {
        $skin = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $this->writeSkin('Vendor_One', 'bundled.json', json_encode($skin, JSON_THROW_ON_ERROR));

        $css = $this->compact($this->loader(['Vendor_One'], $skin['id'])->getInlineCss());
        preg_match('/^:root\{([^}]*)\}(?:\.dark\{([^}]*)\})?$/', $css, $match);

        $defaults = ['--nebula-color-warning' => '#f59e0b', '--nebula-color-error-solid' => '#dc2626', '--nebula-color-success' => '#10b981', '--nebula-color-info' => '#3b82f6'];
        $foregrounds = [
            '--nebula-color-warning' => '--nebula-on-warning',
            '--nebula-color-error-solid' => '--nebula-on-error',
            '--nebula-color-success' => '--nebula-on-success',
            '--nebula-color-info' => '--nebula-on-info',
        ];
        $contrast = new Contrast();

        foreach (['light' => $match[1], 'dark' => ($match[1] . ';' . ($match[2] ?? ''))] as $mode => $body) {
            $declared = [];
            foreach (array_filter(explode(';', $body)) as $declaration) {
                [$name, $value] = explode(':', $declaration, 2);
                $declared[$name] = $value;
            }

            foreach ($foregrounds as $fillVar => $foregroundVar) {
                $fill = $declared[$fillVar] ?? $defaults[$fillVar];
                $foreground = $declared[$foregroundVar] ?? ($foregroundVar === '--nebula-on-error' ? '#ffffff' : '#111827');

                $this->assertGreaterThanOrEqual(
                    Contrast::AA,
                    $contrast->ratio($fill, $foreground),
                    sprintf('%s %s: %s on %s (%s)', $skin['id'], $mode, $foreground, $fill, $fillVar)
                );
            }
        }
    }

    /**
     * A skin that fills nothing adds nothing. The stylesheet default stands, and an emitted
     * foreground for a fill that does not exist would be a claim about a colour nobody set.
     */
    public function testNoFillMeansNoForeground(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean","colors":{"--c":"#fff"}}');

        $this->assertStringNotContainsString(
            '--nebula-on-primary',
            $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss())
        );
    }

    /**
     * A fill this cannot measure — a `var()`, an `oklch()` — is left alone rather than guessed at.
     */
    public function testANonHexFillIsLeftAlone(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'custom' => ['--nebula-button-primary-bg' => 'oklch(0.6 0.2 260)'],
        ], JSON_THROW_ON_ERROR));

        $this->assertStringNotContainsString(
            '--nebula-on-primary',
            $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss())
        );
    }

    public function testASkinWithNoVariablesEmitsNoEmptyRule(): void
    {
        $this->writeSkin('Vendor_One', 'bare.json', '{"id":"bare","label":"Bare"}');

        $this->assertSame('', $this->compact($this->loader(['Vendor_One'], 'bare')->getInlineCss()));
    }

    /** The rule is printed inside a <style> element, so a value must not be able to close it. */
    public function testAValueCannotCloseTheStyleElement(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'colors' => ['--c' => '</style><script>x</script>'],
            'dark' => ['--c' => '</style>'],
        ], JSON_THROW_ON_ERROR));

        $css = $this->loader(['Vendor_One'], 'ocean')->getInlineCss();

        $this->assertStringNotContainsString('<', $css);
        $this->assertStringContainsString('\3C /style>', $css);
    }

    /** A name that is not a plain custom property could write its own rule, or nest. */
    public function testNamesThatAreNotCustomPropertiesAreDropped(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', json_encode([
            'id' => 'ocean',
            'colors' => ['--ok' => '1', 'a}body{x' => '2', '--a.b' => '3', 'plain' => '4'],
        ], JSON_THROW_ON_ERROR));

        $this->assertSame(':root{--ok:1}', $this->compact($this->loader(['Vendor_One'], 'ocean')->getInlineCss()));
    }

    /**
     * Every skin this module ships is written the same way in both modes, and its foreground
     * follows its fill in each.
     *
     * @param string $file
     */
    #[DataProvider('bundledSkins')]
    public function testEveryBundledSkinWritesTheSameDeclarationsInBothModes(string $file): void
    {
        $skin = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $this->writeSkin('Vendor_One', 'bundled.json', json_encode($skin, JSON_THROW_ON_ERROR));

        $css = $this->compact($this->loader(['Vendor_One'], $skin['id'])->getInlineCss());

        preg_match('/^:root\{([^}]*)\}(?:\.dark\{([^}]*)\})?$/', $css, $match);
        $this->assertNotEmpty($match, $skin['id'] . ' did not produce a :root rule, then a .dark rule');

        foreach ([[$match[1], ['colors', 'density', 'shadows', 'transitions', 'accessibility', 'custom']], [$match[2] ?? '', ['dark']]] as [$body, $sections]) {
            $written = [];
            foreach (array_filter(explode(';', $body)) as $declaration) {
                [$name, $value] = explode(':', $declaration, 2);
                $written[$name] = $value;
            }
            unset(
                $written['--nebula-on-primary'],
                $written['--nebula-primary-fill-hover'],
                $written['--nebula-on-success'],
                $written['--nebula-on-info'],
                $written['--nebula-on-warning'],
                $written['--nebula-on-error']
            );

            $expected = [];
            foreach ($sections as $section) {
                foreach ($skin[$section] ?? [] as $name => $value) {
                    $expected[$name] = trim((string) $value);
                }
            }
            $this->assertSame($expected, $written, $skin['id'] . ' ' . $sections[0]);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function bundledSkins(): iterable
    {
        foreach (glob(dirname(__DIR__, 3) . '/view/adminhtml/nebula/skin/*.json') ?: [] as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    // ------------------------------------------------------------- options

    public function testTheOptionSourceListsEverySkin(): void
    {
        $this->writeSkin('Vendor_One', 'ocean.json', '{"id":"ocean","label":"Ocean"}');
        $this->writeSkin('Vendor_Two', 'forest.json', '{"id":"forest"}');

        $options = (new SkinList($this->loader(['Vendor_One', 'Vendor_Two'])))->toOptionArray();

        $this->assertSame(['ocean', 'forest'], array_column($options, 'value'));
        $this->assertSame(['Ocean', 'Forest'], array_map('strval', array_column($options, 'label')));
    }

    public function testTheOptionSourceIsEmptyWhenNoModuleShipsASkin(): void
    {
        $this->assertSame([], (new SkinList($this->loader([])))->toOptionArray());
    }
}
