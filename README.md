# nebula/module-skin
![Nebula Admin](https://img.shields.io/badge/Nebula-Admin-0E6B68) ![Free](https://img.shields.io/badge/Edition-Free-1C6B45) ![Included in Pro](https://img.shields.io/badge/Also%20in-Pro-B4560F)

> Read-only mirror of [admin/src/module-nebula-skin](https://github.com/Nebula-Suite/admin/tree/main/src/module-nebula-skin). Open issues and pull requests there.

Nebula_Skin. Part of the Nebula admin theme for Magento Open Source and MageOS.

```sh
composer require nebula/module-skin:^1.0
php bin/magento setup:upgrade
```

Version 1.0.0 is the initial Nebula release. The licence is not decided yet (see [LICENSE.md](LICENSE.md)). Original author and third-party notices are retained.

All six supplied skins define these grid tokens in both `custom` (light) and
`dark`. Third-party skins inherit defaults from the theme and can override them:

| Token | Purpose |
| --- | --- |
| `--nebula-grid-row-alt-bg` | Odd grid rows and mobile cards |
| `--nebula-boolean-yes-bg` | Yes badge background |
| `--nebula-boolean-yes-color` | Yes label and check icon |
| `--nebula-boolean-no-bg` | No badge background |
| `--nebula-boolean-no-color` | No label and minus icon |

Even rows use `--nebula-bg-primary`; row hover uses `--nebula-bg-hover`.
The badge pairs use opaque backgrounds so their contrast stays consistent on
either stripe. Skin tests check row text and both badge labels against their
backgrounds at a minimum contrast ratio of 4.5:1. Text and icon shape distinguish
the states independently of colour, including the colour-blind presets.
