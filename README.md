# CommunityHub

All-in-one WordPress community builder — Gutenberg-native, no BuddyPress/BuddyBoss/Elementor dependency — plus a companion block (FSE) theme.

| Product | Slug | What it is | Requires |
| --- | --- | --- | --- |
| CommunityHub plugin | `communityhub` | 10 modules (A–J), 25 Gutenberg blocks, 21 custom tables, REST API `communityhub/v1`, 5 starter-site templates | WordPress 6.5+, PHP 8.2+ |
| CommunityHub theme | `communityhub` | Block (FSE) theme: 11 templates, 20 patterns, block styles/variations, one-click plugin recommendation | WordPress 6.5+, PHP 8.0+ |

## Repository layout

```
.
├── communityhub/   # The plugin (communityhub.php, includes/, assets/, tests/, CI workflow)
└── docs/           # Full documentation set (specs, phases 00–24, decisions, progress)
```

## Documentation

Start with [docs/README.md](docs/README.md) (index), or jump straight to:

- [Project overview](docs/PROJECT_OVERVIEW.md)
- [Roadmap (phase plan 00–19 plugin track, 20–24 theme track)](docs/ROADMAP.md)
- [Architecture decisions](docs/decisions/ARCHITECTURE_DECISIONS.md)
- [Development log & project status](docs/progress/PROJECT_STATUS.md)

## Development

The plugin ships its own CI workflow ([communityhub/.github/workflows/ci.yml](communityhub/.github/workflows/ci.yml)): WPCS + PHPStan + ESLint/stylelint, a PHPUnit matrix (WP latest/6.5 × PHP 8.2/8.3 × single/multisite via wp-env), a MySQL 8 / MariaDB migration suite, and a secrets gate.

```bash
cd communityhub
npm install          # JS tooling (wp-scripts)
composer install    # PHP dev tooling (phpcs, phpstan, wp-phpunit)
npx wp-env start
npx wp-env run tests-cli --env-cwd=wp-content/plugins/communityhub vendor/bin/phpunit
```

## Status

Documentation: complete (67 files). Implementation: PHASE_00–PHASE_02 code-complete (CI verification pending). Track state in [docs/progress/PROJECT_STATUS.md](docs/progress/PROJECT_STATUS.md) and [docs/progress/TASK_TRACKER.md](docs/progress/TASK_TRACKER.md).

## License

GPL-2.0-or-later (plugin and theme), compatible with the WordPress.org directories.
