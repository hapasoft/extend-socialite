# Changelog

All notable changes to `extend-socialite` will be documented in this file

## 1.1.0 - 2026-12-22

- Added Sign in with Apple: the `apple` driver.
  - `Socialite::driver('apple')->getUserFromToken($identityToken)` verifies an identity token from an iOS, Android or web app against Apple's public keys and returns the user.
  - Web login with `redirect()` / `user()`, including the user's name, which Apple sends only on the first login.
  - The client secret is generated and signed for you from `team_id`, `key_id` and `private_key`; a pre-generated `client_secret` works too.
- Requires `firebase/php-jwt` `^6.4|^7.0`, which Laravel Socialite already installs.
- Tests added; CI runs on PHP 8.1–8.4 with Laravel 8 to 12.

## 1.0.1

- Fixed the Facebook provider mismatch.

## 1.0.0

- Initial release: `getUserFromToken($token)` for Google, Facebook, GitHub, LinkedIn, Twitter and X.
