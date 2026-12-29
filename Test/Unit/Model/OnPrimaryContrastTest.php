<?php

declare(strict_types=1);

namespace Nebula\Skin\Test\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Skin\Model\Contrast;

/**
 * Every skin's primary fill has a readable foreground, in both modes.
 *
 * The nineteen text tones are checked against their surfaces; the colour ON a primary fill was a
 * literal `#fff` in eleven stylesheets, so it was not a token and nothing checked it. It was wrong
 * on eighteen of the thirty-six pairs — `high-contrast` at 1.91:1 on its own primary, `siteation`
 * at 1.92:1 in dark (#124).
 *
 * `Contrast::foregroundFor()` now picks it, so this asserts the pair it produces rather than a
 * list anyone has to maintain. That is the point: a twentieth skin declares a fill and this test
 * tells its author immediately if the fill cannot carry a label at all.
 */
class OnPrimaryContrastTest extends TestCase
{
    private const PRIMARY_VAR = '--nebula-button-primary-bg';

    private Contrast $contrast;

    protected function setUp(): void
    {
        $this->contrast = new Contrast();
    }

    #[DataProvider('skinPrimaries')]
    public function testTheComputedForegroundClearsAa(string $skin, string $mode, string $primary): void
    {
        $foreground = $this->contrast->foregroundFor($primary);
        $ratio = $this->contrast->ratio($primary, $foreground);

        $this->assertGreaterThanOrEqual(
            Contrast::AA,
            $ratio,
            sprintf(
                '%s/%s fills a primary surface with %s. The best available foreground is %s at '
                . '%.2f:1, under the %.1f:1 floor for a button label. No foreground fixes this — '
                . 'the fill itself is the problem, and the skin has to choose another.',
                $skin,
                $mode,
                $primary,
                $foreground,
                $ratio,
                Contrast::AA
            )
        );
    }

    /**
     * The hovered fill moves away from the foreground, so a label that reads at rest still reads
     * under the pointer.
     */
    #[DataProvider('skinPrimaries')]
    public function testTheHoverFillKeepsTheLabelReadable(string $skin, string $mode, string $primary): void
    {
        $foreground = $this->contrast->foregroundFor($primary);
        $hover = $this->contrast->hoverFor($primary, $foreground);

        $this->assertGreaterThanOrEqual(
            min(Contrast::AA, $this->contrast->ratio($primary, $foreground)),
            $this->contrast->ratio($hover, $foreground),
            sprintf('%s/%s hovers to %s, which carries %s worse than the %s it started from.', $skin, $mode, $hover, $foreground, $primary)
        );
    }

    /**
     * A skin that states no primary inherits the stylesheet default, which is checked by the case
     * below rather than skipped in silence.
     */
    public function testTheDefaultForegroundClearsAaOnTheBaseRamp(): void
    {
        // --color-nebula-600, the fill when no skin is active.
        $primary = '#4f46e5';

        $this->assertGreaterThanOrEqual(
            Contrast::AA,
            $this->contrast->ratio($primary, Contrast::ON_DARK),
            'tokens.css defaults --nebula-on-primary to white; the base ramp has to carry it.'
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function skinPrimaries(): array
    {
        $cases = [];

        foreach (self::primaryFills() as $key => [$name, $mode, $primary]) {
            if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $primary)) {
                $cases[$key] = [$name, $mode, $primary];
            }
        }

        return $cases;
    }

    /**
     * Every primary fill a skin states.
     *
     * @return array<string, array{string, string, string}> skin/mode => [skin, mode, fill]
     */
    private static function primaryFills(): array
    {
        $fills = [];

        foreach (glob(dirname(__DIR__, 3) . '/view/adminhtml/nebula/skin/*.json') ?: [] as $file) {
            $skin = json_decode((string) file_get_contents($file), true);
            $name = basename($file, '.json');

            if (!is_array($skin)) {
                continue;
            }

            foreach (['custom', 'dark'] as $mode) {
                $primary = $skin[$mode][self::PRIMARY_VAR] ?? null;
                if (is_string($primary)) {
                    $fills[$name . '/' . $mode] = [$name, $mode, $primary];
                }
            }
        }

        return $fills;
    }

    /**
     * The provider is the gate's coverage, so an empty one is a silent pass. Six skins in two
     * modes; the floor is deliberately below that so adding a skin does not fail here.
     */
    public function testEverySkinIsActuallyCovered(): void
    {
        $this->assertGreaterThanOrEqual(
            12,
            count(self::skinPrimaries()),
            'Fewer primary fills found than skins ship. A skin that stopped declaring '
            . self::PRIMARY_VAR . ' is not being checked.'
        );
    }
}
