<?php

declare(strict_types=1);

namespace Nebula\Skin\Test\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Nebula\Skin\Model\Contrast;

class GridPresentationContrastTest extends TestCase
{
    #[DataProvider('skinModes')]
    public function testRowsAndBooleanLabelsRemainReadable(array $variables): void
    {
        $contrast = new Contrast();
        $this->assertNotSame($variables['--nebula-bg-primary'], $variables['--nebula-grid-row-alt-bg']);
        foreach (
            [
            ['--nebula-bg-primary', '--nebula-text-secondary'],
            ['--nebula-grid-row-alt-bg', '--nebula-text-secondary'],
            ['--nebula-boolean-yes-bg', '--nebula-boolean-yes-color'],
            ['--nebula-boolean-no-bg', '--nebula-boolean-no-color'],
            ] as [$background, $foreground]
        ) {
            $this->assertGreaterThanOrEqual(Contrast::AA, $contrast->ratio(
                $variables[$background],
                $variables[$foreground]
            ), $foreground . ' on ' . $background);
        }
    }

    public static function skinModes(): array
    {
        $cases = [];
        foreach (glob(dirname(__DIR__, 3) . '/view/adminhtml/nebula/skin/*.json') ?: [] as $file) {
            $skin = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $cases[$skin['id'] . '/light'] = [$skin['custom']];
            $cases[$skin['id'] . '/dark'] = [array_merge($skin['custom'], $skin['dark'])];
        }
        return $cases;
    }

    public function testBothModesOfEveryShippedSkinAreCovered(): void
    {
        $this->assertGreaterThanOrEqual(12, count(self::skinModes()));
    }
}
