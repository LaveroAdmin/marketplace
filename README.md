# LaveroAdmin Extension Marketplace

A visual extension manager and marketplace for LaveroAdmin panel.

## Features

- Extension catalog with category filters and search
- Quick installation via Composer, or via ZIP into `app/Admin/Extensions` (falls back to `storage/app/lavero-extensions` when that directory is not writable)
- Status tracking of installed versions and available updates
- Re-importing static assets and migrations
- One-click publishing of extension resources (`views`, `lang`, `assets`, `config`, `migrations`) for safe customization without SSH
- Copyable terminal command for manual installation

## Installation

```bash
composer require laveroadmin/marketplace
php artisan admin:import marketplace
```

## Publishing

Publish extension resources safely for customization:

```bash
php artisan admin:publish marketplace
php artisan vendor:publish --tag=lavero-admin-marketplace-views
php artisan vendor:publish --tag=lavero-admin-marketplace-lang
```

## License

Licensed under [The MIT License (MIT)](LICENSE).
