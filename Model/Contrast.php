<?php

declare(strict_types=1);

namespace Nebula\Skin\Model;

/**
 * WCAG relative luminance and contrast, and the one decision that needs them.
 *
 * A skin picks the colour it fills a primary button with. What goes ON that fill was a literal
 * `#fff` in eleven stylesheets, which is a guess that happened to be wrong on eighteen of the
 * thirty-six skin-and-mode pairs — the skin named `high-contrast` worst of all at 1.91:1 (#124).
 *
 * Choosing it here rather than in the skin files is deliberate. Thirty-six hand-picked values go
 * stale and skin twenty repeats the omission, which is how this happened; a skin author picks the
 * fill and gets the foreground for it.
 */
class Contrast
{
    /**
     * Foreground candidates, brightest first. Near-black rather than pure black: `#111827` is the
     * ink the admin already reads as text, and pure black on a mid-tone fill is harsher than the
     * ratio suggests.
     */
    public const ON_LIGHT = '#111827';
    public const ON_DARK = '#ffffff';

    /** WCAG AA for normal text. A primary button's label is normal text. */
    public const AA = 4.5;

    /**
     * The better of white and near-black on the given background.
     *
     * Better, not "white unless it fails": on `#6366f1` white is 4.47:1 and the ink is 4.23:1, so
     * neither clears AA and picking the higher one is the only honest answer. The gate reports
     * that pair rather than this method hiding it.
     */
    public function foregroundFor(string $background): string
    {
        return $this->ratio($background, self::ON_DARK) >= $this->ratio($background, self::ON_LIGHT)
            ? self::ON_DARK
            : self::ON_LIGHT;
    }

    /**
     * The fill a hovered button moves to: the fill pushed away from its foreground, so the label
     * never loses ground to the hover. At least 12% towards black (under a white foreground) or
     * white (under the ink), and further when that is what it takes to reach AA.
     */
    public function hoverFor(string $fill, string $foreground): string
    {
        $towards = $foreground === self::ON_DARK ? '#000000' : '#ffffff';
        $shifted = $fill;

        for ($share = 0.12; $share <= 0.5; $share += 0.04) {
            $shifted = $this->mix($fill, $towards, $share);
            if ($this->ratio($shifted, $foreground) >= self::AA) {
                break;
            }
        }

        return $shifted;
    }

    /**
     * @return float the WCAG 2.x contrast ratio, 1.0 to 21.0
     */
    public function ratio(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        $lighter = max($la, $lb);
        $darker = min($la, $lb);

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    /**
     * A hex colour this class can reason about. Anything else — a `var()`, an `oklch()`, a
     * gradient — is a value only the browser can resolve, and the caller leaves it alone rather
     * than guessing at it.
     */
    public function isHex(string $value): bool
    {
        return (bool) preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', trim($value));
    }

    private function mix(string $from, string $to, float $share): string
    {
        $a = $this->channels($from);
        $b = $this->channels($to);
        $hex = '#';

        foreach ([0, 1, 2] as $i) {
            $hex .= str_pad(dechex((int) round(($a[$i] * (1 - $share) + $b[$i] * $share) * 255)), 2, '0', STR_PAD_LEFT);
        }

        return $hex;
    }

    private function luminance(string $hex): float
    {
        [$r, $g, $b] = $this->channels($hex);

        return 0.2126 * $this->linear($r) + 0.7152 * $this->linear($g) + 0.0722 * $this->linear($b);
    }

    /**
     * @return array{float, float, float} sRGB channels, 0..1
     */
    private function channels(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];
    }

    private function linear(float $channel): float
    {
        return $channel <= 0.04045
            ? $channel / 12.92
            : (($channel + 0.055) / 1.055) ** 2.4;
    }
}
