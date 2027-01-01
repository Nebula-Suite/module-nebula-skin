<?php

declare(strict_types=1);

namespace Nebula\Skin\Model;

use Fylgja\PropsBuilder\PropsBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Loads skin presets from all modules.
 * Scans: view/adminhtml/nebula/skin/*.json in every module.
 *
 * JSON format supports:
 * - "colors"       → --color-nebula-* overrides
 * - "dark"         → dark mode color overrides
 * - "density"      → spacing, font sizes, radius, sidebar widths
 * - "shadows"      → shadow overrides
 * - "transitions"  → animation speed overrides
 * - "accessibility"→ status color overrides for color-blind users
 * - "custom"       → any arbitrary CSS variables
 */
class SkinLoader
{
    /** @var string[] Sections in JSON that map to CSS variables */
    private const CSS_SECTIONS = ['colors', 'density', 'shadows', 'transitions', 'accessibility', 'custom'];

    /**
     * Hard cap on skin-file size. Real skin JSONs are <1 KiB; the cap is a
     * defense-in-depth ceiling against a malformed or maliciously oversized
     * file in any module's view/adminhtml/nebula/skin/ directory.
     */
    private const MAX_SKIN_SIZE = 262144; // 256 KiB

    private const DEFAULT_SKIN = 'slate';

    /**
     * Props Builder drops a trailing `-default` from a name (`--nebula-border-default` would
     * become `--nebula-border`). The name is written with this suffix instead and restored after.
     */
    private const DEFAULT_GUARD = 'zzkeep';

    /**
     * The variable every skin fills a primary surface with — every shipped skin declares it in
     * both its light and dark sets — and the foreground computed to sit on it.
     */
    private const PRIMARY_VAR = '--nebula-button-primary-bg';
    private const FOREGROUND_VAR = '--nebula-on-primary';
    private const HOVER_VAR = 'nebula-primary-fill-hover';

    /**
     * Every solid fill that carries text, and the variable holding the foreground computed for it.
     * Status fills are chosen per skin for their own job (a tint, an icon, a border), so the primary
     * foreground says nothing about whether text on them is readable (#15).
     */
    private const FILLS = [
        self::PRIMARY_VAR => self::FOREGROUND_VAR,
        '--nebula-color-success' => '--nebula-on-success',
        '--nebula-color-info' => '--nebula-on-info',
        '--nebula-color-warning' => '--nebula-on-warning',
        '--nebula-color-error-solid' => '--nebula-on-error',
    ];

    /** @var array<string, mixed>|null */
    private ?array $skins = null;

    public function __construct(
        private readonly Json $json,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ModuleDirReader $dirReader,
        private readonly ModuleListInterface $moduleList,
        private readonly Contrast $contrast,
    ) {
    }

    public function getAvailableSkins(): array
    {
        if ($this->skins !== null) {
            return $this->skins;
        }

        $this->skins = [];

        foreach ($this->moduleList->getNames() as $moduleName) {
            $moduleDir = $this->dirReader->getModuleDir('', $moduleName);
            $files = glob($moduleDir . '/view/adminhtml/nebula/skin/*.json') ?: [];

            foreach ($files as $file) {
                try {
                    // Read at most MAX_SKIN_SIZE bytes. A truncated read will
                    // fail JSON parsing and fall into the catch — better than
                    // letting a 500MB file blow PHP memory.
                    $content = file_get_contents($file, false, null, 0, self::MAX_SKIN_SIZE);
                    if ($content === false || $content === '') {
                        continue;
                    }
                    $skin = $this->json->unserialize($content);

                    if (isset($skin['id'])) {
                        $skin['label'] = $skin['label'] ?? ucfirst($skin['id']);
                        $this->skins[$skin['id']] = $skin;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        return $this->skins;
    }

    /**
     * The configured skin when an installed module ships it, otherwise Slate.
     *
     * A store can hold an id whose module was removed (such as a skin
     * from the separate skins package); it falls back rather than rendering unskinned.
     *
     * @return string
     */
    public function getActiveSkinId(): string
    {
        $configured = (string) $this->scopeConfig->getValue('nebula/theme/skin');

        return isset($this->getAvailableSkins()[$configured]) ? $configured : self::DEFAULT_SKIN;
    }

    /**
     * Generate complete inline CSS for the active skin.
     * Outputs :root {} for light mode and .dark {} for dark mode overrides.
     */
    public function getInlineCss(): string
    {
        $skinId = $this->getActiveSkinId();

        $skins = $this->getAvailableSkins();
        $skin = $skins[$skinId] ?? null;

        if (!$skin) {
            return '';
        }

        $light = $this->collectVariables($skin);
        $dark = $this->toProps($skin['dark'] ?? []);

        foreach (self::FILLS as $fill => $foreground) {
            $light = $this->withForeground($light, $this->fillIn($skin, $fill), $foreground);
            $dark = $this->withForeground($dark, $this->fillIn($skin, $fill, 'dark'), $foreground);
        }

        return $this->rule(':root', $light) . $this->rule('.dark', $dark);
    }

    /**
     * Writes one rule with Fylgja's Props Builder, the way the storefront's RootCss does.
     *
     * @param string $selector
     * @param array<string, string> $props `name => value` without the leading `--`
     * @return string the rule, or '' when there is nothing to write
     */
    private function rule(string $selector, array $props): string
    {
        if ($props === []) {
            return '';
        }

        $css = PropsBuilder::build($props, 'skin.css', writeToFile: false, selector: $selector);

        // Props Builder does not escape, and the rule is printed inside a <style> element.
        $css = str_replace('-default' . self::DEFAULT_GUARD . ':', '-default:', $css);

        return trim(str_replace('<', '\3C ', $css));
    }

    /**
     * Append the foreground for whatever this section fills a surface with.
     *
     * Emitted beside the fill rather than written into the skin file, so a skin author picks one
     * colour and the pair stays in step. A section that sets no primary adds nothing, and the
     * stylesheet's own default stands.
     *
     * @param array<string, string> $props the section's properties
     * @param string $fill the fill for this section, or '' when it sets none
     * @param string $foreground the custom property that carries the computed foreground
     * @return array<string, string>
     */
    private function withForeground(array $props, string $fill, string $foreground): array
    {
        if ($fill === '' || !$this->contrast->isHex($fill)) {
            return $props;
        }

        $ink = $this->contrast->foregroundFor($fill);
        $props[substr($foreground, 2)] = $ink;

        if ($foreground === self::FOREGROUND_VAR) {
            $props[self::HOVER_VAR] = $this->contrast->hoverFor($fill, $ink);
        }

        return $props;
    }

    /**
     * The fill a section states for a variable, if it states one. `dark` is a flat map; the light
     * sections are the several this loader already walks, where a later one wins as in
     * collectVariables().
     *
     * @param array<string, mixed> $skin
     */
    private function fillIn(array $skin, string $variable, ?string $section = null): string
    {
        if ($section !== null) {
            $value = $skin[$section][$variable] ?? '';

            return is_string($value) ? $value : '';
        }

        $found = '';
        foreach (self::CSS_SECTIONS as $name) {
            $value = $skin[$name][$variable] ?? null;
            if (is_string($value) && $value !== '') {
                $found = $value;
            }
        }

        return $found;
    }

    /**
     * Collect all CSS variables from the skin's sections.
     *
     * @param array<string, mixed> $skin
     * @return array<string, string>
     */
    private function collectVariables(array $skin): array
    {
        $props = [];

        foreach (self::CSS_SECTIONS as $section) {
            if (!empty($skin[$section]) && is_array($skin[$section])) {
                foreach ($this->toProps($skin[$section]) as $name => $value) {
                    $props[$name] = $value;
                }
            }
        }

        return $props;
    }

    /**
     * Turns a section's `--name => value` map into Props Builder input.
     *
     * Names that are not a plain custom property are dropped: Props Builder reads a dot as
     * nesting, and a name is written into the rule as is. The result is for rule() only.
     *
     * @param mixed $variables
     * @return array<string, string>
     */
    private function toProps(mixed $variables): array
    {
        $props = [];

        if (!is_array($variables)) {
            return $props;
        }

        foreach ($variables as $name => $value) {
            if (!is_string($name) || !preg_match('/^--[A-Za-z0-9_-]+$/', $name) || !is_scalar($value)) {
                continue;
            }
            $name = substr($name, 2);
            $props[str_ends_with($name, '-default') ? $name . self::DEFAULT_GUARD : $name] = (string) $value;
        }

        return $props;
    }
}
