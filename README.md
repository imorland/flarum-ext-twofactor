# 2FA

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/ianm/twofactor.svg)](https://packagist.org/packages/ianm/twofactor) [![Total Downloads](https://img.shields.io/packagist/dt/ianm/twofactor.svg)](https://packagist.org/packages/ianm/twofactor)

A [Flarum](http://flarum.org) extension. 2FA for Flarum

## Requirements

This extension requires PHP 8.3 or later.

## Features

- Enforces `admin` accounts to have 2FA enabled for increased security
- Configure which additional user groups should also be enforced
- Supports all common authentication apps
- Protects `login`, `forgot password` endpoints
- Integrates with `fof/oauth` to protect OAuth logins to protected accounts, including [sign-ins from native apps](#native-app-sign-in)
- 2FA Enabled/Disabled notifications
- 2FA Status page, with a check that your authentication app's codes are accepted
- Backup/recovery codes, which users can regenerate from their security page
- Security keys and passkeys (WebAuthn/FIDO2, including older U2F keys) as an alternative to the app code
- Option to delete developer access tokens after X days of no usage
- Applies group 2FA requirements to applications connected through `flarum/oauth-provider`
- `is:2fa` filter on the admin user list for those who may see 2FA status
- Records 2FA activity in the audit log when `flarum/audit` is enabled

## Permissions

This extension provides the ability to view the status of 2FA of other users (intended for admin and/or moderator use). In order for this to function correctly, you must also set the permission `Moderate Access Tokens` to at least the same group as you require for `View 2FA status of other users`.

`Manage 2FA for other users` allows turning 2FA off for someone else, and shows whether they have it on. Only admins can turn it off for an admin. Opening another user's security page to do so also needs `Moderate Access Tokens`. Only the account's owner can turn 2FA on or change device.

## Installation

Install with composer:

```sh
composer require ianm/twofactor:"*"
```

## Updating

```sh
composer update ianm/twofactor
php flarum migrate
php flarum cache:clear
```

## Usage

### CLI
Sign-in and "remember me" token lengths are set in core, on the Advanced page under Sessions. Developer tokens never expire there, so this extension can delete unused ones. While that setting is on, you may also run it from the CLI, which uses the number of days from the extension settings:
```bash
php flarum twofactor:kill-inactive-tokens
```

Before Flarum 2.1, this extension also deleted inactive session and "remember me" tokens (after 30 days by default). Updating moves that limit to core's "remember me" length, unless core's is already shorter.

TODO

#### Recovering a locked-out account
If a user, for example an admin, loses both their authentication device and their backup codes, disable 2FA for them from the CLI. Pass a username, email address or user ID:
```bash
php flarum twofactor:disable <user>
```
Add `--force` to skip the confirmation prompt. The user is notified, and if one of their groups requires 2FA they will be asked to set it up again.

Users with the "Manage 2FA for other users" permission can also disable 2FA for another user from that user's security page, including users whose groups require 2FA. Only admins can do so for another admin.

### Security keys
Once 2FA is on, users can add hardware security keys or passkeys on their security page, next to their authentication app. A key can then be used in place of a code in the log in modal, on the maintenance log in page, for password reset, `fof/oauth` sign-in and turning 2FA off, and to confirm the current device when changing device. Testing the app's codes, setting up the new device and regenerating backup codes still need a code from the app. Adding a key needs a code from the app or a key already added; a backup code isn't accepted. The app and backup codes keep working, as the way back in if a key is lost. Turning 2FA off removes the user's keys.

- Keys need the forum to be served over HTTPS (or from `localhost`), on a domain name: browsers refuse WebAuthn on an IP address.
- Keys are tied to the host in the forum's `url` in `config.php`. If the forum moves to another domain, keys added before stop working; users can still log in with their app and add them again.
- API clients that log in through `POST /api/token` without a browser keep using codes. When the account has keys, the `two_factor_required` and `two_factor_incorrect` errors carry a WebAuthn challenge in `meta.securityKey`, and the key's response can be sent as `twoFactorToken`: a JSON string `{"type":"webauthn","id":…,"clientDataJSON":…,"authenticatorData":…,"signature":…}`, with the binary values base64url-encoded.

### Native app sign-in
[`fof/oauth`](https://github.com/FriendsOfFlarum/oauth#native-app-sign-in) (2.1.3 or later) lets a forum's own mobile or desktop app sign members in through `POST /api/fof/oauth/<provider>/token`. When the account has 2FA, the app also sends a code from the authentication app, or a backup code, as `twoFactorToken`. The app has to handle these errors:

| `error` | Status | Meaning |
|---|---|---|
| `two_factor_required` | 400 | The account has 2FA. Ask for a code, and send the same request again with it as `twoFactorToken`. |
| `two_factor_incorrect` | 400 | The code is wrong. Ask again. |
| `too_many_attempts` | 429 | Too many wrong codes, here or on the website. The app may have to wait up to 10 minutes. |
| `two_factor_setup_required` | 403 | One of the member's groups requires 2FA, and they haven't set it up. They have to do that on the forum first. |

Security keys can't be used there. Their owners always have an authentication app too.

The group requirement is checked at sign-in. Members already signed in to the app when a group starts requiring 2FA, or when they join one that does, stay signed in.

### Audit log
When [`flarum/audit`](https://docs.flarum.org/extensions/audit) is enabled, these actions are recorded:

- `user.two_factor_enabled`: a user enabled 2FA
- `user.two_factor_disabled`: 2FA was disabled, by the user or by someone allowed to manage 2FA for others
- `user.two_factor_device_changed`: a user moved 2FA to a new device
- `user.two_factor_backup_codes_regenerated`: a user replaced their backup codes with a new set
- `user.two_factor_backup_code_used`: a backup code was used (payload includes how many remain)
- `user.two_factor_security_key_added` / `user.two_factor_security_key_removed`: a user added or removed a security key (payload includes its name)
- `group.two_factor_required` / `group.two_factor_not_required`: an admin changed whether a group requires 2FA

## Screenshots
##### QR Code setup
![qr-code-setup](https://github.com/imorland/flarum-ext-twofactor/assets/16573496/dbf6c4d1-ac1f-4de9-b966-0065529e8edf)
##### Manual setup
![manual setup](https://github.com/imorland/flarum-ext-twofactor/assets/16573496/555078cc-041d-4ac3-a0c9-b3ed87ca181b)
##### Security tab integration
![security tab integration](https://github.com/imorland/flarum-ext-twofactor/assets/16573496/f0247afe-16f4-4ccf-b09c-0637d7b9c783)

##### Enabled/Disabled notifications
![notifications](https://github.com/imorland/flarum-ext-twofactor/assets/16573496/d5c052e2-bb08-4c3a-a24d-ac8c4b9e3f57)

##### Admin user list status icon
![userlist](https://github.com/imorland/flarum-ext-twofactor/assets/16573496/9c1a58c9-919b-4552-ad1f-f022a5240f17)

## Extensibility

### Disabling 2FA for specific OAuth providers

If you are building an extension that integrates with `fof/oauth` and want certain providers to bypass the 2FA challenge entirely, use the `TwoFactor` extender in your extension's `extend.php`. Wrap it in a `Conditional` so it only activates when `ianm/twofactor` is enabled:

```php
use Flarum\Extend\Conditional;
use IanM\TwoFactor\Extend\TwoFactor;

return [
    // ...
    (new Conditional())
        ->whenExtensionEnabled('ianm-twofactor', fn () => [
            (new TwoFactor())->disable('my-oauth-provider'),
        ]),
];
```

The provider name must match the string identifier used when registering the provider with `fof/oauth` (e.g. `'github'`, `'google'`, `'discord'`). Multiple providers can be chained:

```php
(new Conditional())
    ->whenExtensionEnabled('ianm-twofactor', fn () => [
        (new TwoFactor())
            ->disable('github')
            ->disable('google'),
    ]),
```

> **Note:** This only bypasses the OAuth 2FA interception, in the browser and in native apps. Members whose group requires 2FA still have to set it up. Users who log in directly (username + password) are unaffected and will still be required to complete 2FA if it is enabled on their account.

## Links

- [Packagist](https://packagist.org/packages/ianm/twofactor)
- [GitHub](https://github.com/imorland/flarum-ext-twofactor)
- [Discuss](https://discuss.flarum.org/d/33339)

## Support

Please consider supporting my extension development and maintenance work.

<a href="https://www.buymeacoffee.com/ianm1" target="_blank"><img src="https://cdn.buymeacoffee.com/buttons/default-orange.png" alt="Buy Me A Coffee" height="41" width="174"></a>
