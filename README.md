# Statamic MailerLite

[![Latest Version on Packagist](https://img.shields.io/packagist/v/concept7/statamic-mailerlite.svg?style=flat-square)](https://packagist.org/packages/concept7/statamic-mailerlite)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/concept7/statamic-mailerlite/run-tests.yml?branch=0.x&label=tests&style=flat-square)](https://github.com/concept7/statamic-mailerlite/actions?query=workflow%3Arun-tests+branch%3A0.x)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/concept7/statamic-mailerlite/fix-php-code-style-issues.yml?branch=0.x&label=code%20style&style=flat-square)](https://github.com/concept7/statamic-mailerlite/actions?query=workflow%3A%22Fix+PHP+code+style+issues%22+branch%3A0.x)
[![Total Downloads](https://img.shields.io/packagist/dt/concept7/statamic-mailerlite.svg?style=flat-square)](https://packagist.org/packages/concept7/statamic-mailerlite)

A Statamic addon that automatically subscribes form submissions to [MailerLite](https://www.mailerlite.com), with per-form configuration for subscriber groups and field mapping, manageable from the Control Panel.

## Requirements

- PHP 8.4+
- Statamic 6
- Laravel 12 or 13

## Installation

You can install the addon via composer:

```bash
composer require concept7/statamic-mailerlite
```

## Configuration

Add your MailerLite API key in the Control Panel under the addon's settings (**Tools → Addons → Statamic MailerLite**). Without an API key, submissions are silently skipped.

## Usage

Every form's **Configure** page in the Control Panel gets a **MailerLite** section:

- **Enable MailerLite sync** — toggle syncing for the form on or off.
- **Groups** — pick the MailerLite groups subscribers are added to, loaded live from your account.
- **Field mapping** — map form fields to MailerLite subscriber fields. Map one field to `email`; submissions without an email value are skipped.

The settings are saved on the form itself, so they are version controlled and deployed along with your other form YAML.

## How it works

When a form submission is created, a listener checks the form's MailerLite settings. If syncing is enabled and a field mapping is present, a queued job sends the subscriber — with the mapped fields, the selected group, and the submitter's IP address (which MailerLite uses as a consent and spam signal) — to MailerLite. Make sure a queue worker is running (or use the `sync` queue driver) for subscribers to be created.

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Jan Henk Hazelaar](https://github.com/jhhazelaar)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
