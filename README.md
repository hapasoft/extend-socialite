# Extend Socialite

[![Latest Version on Packagist](https://img.shields.io/packagist/v/hapasoft/extend-socialite.svg?style=flat-square)](https://packagist.org/packages/hapasoft/extend-socialite)
[![Total Downloads](https://img.shields.io/packagist/dt/hapasoft/extend-socialite.svg?style=flat-square)](https://packagist.org/packages/hapasoft/extend-socialite)
![GitHub Actions](https://github.com/hapasoft/extend-socialite/actions/workflows/main.yml/badge.svg)

An extended version of [Laravel Socialite](https://laravel.com/docs/socialite). It adds:

- **`getUserFromToken($token)`** on every driver, to get the user from a token your mobile app or SPA sends to your API. The returned user also carries the token and the provider name.
- **Sign in with Apple** (`apple` driver), for both web login and tokens from iOS, Android or web apps.

Everything else works exactly as in Socialite.

| Driver     | `getUserFromToken($token)` takes |
|------------|----------------------------------|
| `google`   | access token                     |
| `facebook` | access token                     |
| `github`   | access token                     |
| `linkedin` | access token                     |
| `twitter`  | access token                     |
| `x`        | access token                     |
| `apple`    | identity token (`id_token`)      |

## Requirements

- PHP 8.1+
- Laravel 8, 9, 10, 11 or 12
- `laravel/socialite` 5.16+

## Installation

```bash
composer require hapasoft/extend-socialite
```

The service provider is registered automatically.

### Upgrading from 1.0.x

```bash
composer update hapasoft/extend-socialite
```

1.1 adds the `apple` driver and changes nothing else. Add the Apple config below to start using it.

## Configuration

Add the credentials of each provider you use to `config/services.php`:

```php
'google' => [
    'client_id' => env('GOOGLE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    'redirect' => env('GOOGLE_REDIRECT_URI'),
],

// facebook, github, linkedin, twitter and x use the same three keys.
```

## Usage

### Get a user from a token (API / mobile apps)

```php
use Laravel\Socialite\Facades\Socialite;

$user = Socialite::driver($provider)->getUserFromToken($token);

$user->getId();
$user->getName();
$user->getEmail();
$user->token;                    // the token you passed in
$user->attributes['provider'];   // e.g. "google"
```

An example API endpoint:

```php
Route::post('/auth/{provider}/token', function (Request $request, string $provider) {
    $request->validate(['token' => 'required|string']);

    $socialUser = Socialite::driver($provider)->getUserFromToken($request->token);

    $user = User::updateOrCreate(
        ['provider' => $provider, 'provider_id' => $socialUser->getId()],
        ['name' => $socialUser->getName(), 'email' => $socialUser->getEmail()],
    );

    return ['token' => $user->createToken('api')->plainTextToken];
});
```

### Web login

Redirect and callback work as in Socialite:

```php
Route::get('/auth/{provider}/redirect', fn (string $provider) => Socialite::driver($provider)->redirect());

Route::get('/auth/{provider}/callback', function (string $provider) {
    $user = Socialite::driver($provider)->user();
    // ...
});
```

## Sign in with Apple

### 1. Set up Apple

In the [Apple Developer account](https://developer.apple.com/account/resources), under **Certificates, Identifiers & Profiles**:

1. **App ID** (Identifiers → App IDs): enable the **Sign in with Apple** capability. Its bundle ID, e.g. `com.example.app`, is the client ID for tokens from your iOS app.
2. **Services ID** (Identifiers → Services IDs), for web login: create one, e.g. `com.example.web`, enable **Sign in with Apple**, and add your domain and the return URL, e.g. `https://example.com/auth/apple/callback`. Apple accepts only HTTPS URLs, not `localhost`.
3. **Key** (Keys): create a key with **Sign in with Apple** enabled and download the `.p8` file. You can download it only once. Note its **Key ID**.
4. Your **Team ID** is shown at the top right of the developer account.

### 2. Configure

`config/services.php`:

```php
'apple' => [
    'client_id' => env('APPLE_CLIENT_ID'),                   // Services ID (web) or bundle ID (app only)
    'redirect' => env('APPLE_REDIRECT_URI'),
    'team_id' => env('APPLE_TEAM_ID'),
    'key_id' => env('APPLE_KEY_ID'),
    'private_key' => env('APPLE_PRIVATE_KEY'),               // path to the .p8 file, or its contents
    'allowed_client_ids' => env('APPLE_ALLOWED_CLIENT_IDS'), // optional, more client IDs, comma separated
],
```

`.env`:

```dotenv
APPLE_CLIENT_ID=com.example.web
APPLE_REDIRECT_URI=https://example.com/auth/apple/callback
APPLE_TEAM_ID=ABCDE12345
APPLE_KEY_ID=XYZ987WXYZ
APPLE_PRIVATE_KEY=/full/path/to/storage/app/apple/AuthKey_XYZ987WXYZ.p8
APPLE_ALLOWED_CLIENT_IDS=com.example.app
```

- **Client secret**: the package generates and signs it for you on each request from `team_id`, `key_id` and `private_key`. You don't need to create one. If you'd rather use one you generated yourself, set `client_secret` instead. Apple's client secrets expire after at most 6 months.
- **Private key**: give either the file path or the key contents. Contents on one line with `\n` in `.env` work too. Keep the `.p8` file out of your public folder and out of git.
- **`allowed_client_ids`**: identity tokens carry the client ID they were issued to. Tokens from your iOS app carry the bundle ID, tokens from web login carry the Services ID. List every ID other than `client_id` that your API should accept. Tokens issued to any other app are rejected.
- `client_id` is the only required key if you only verify tokens from an app (`getUserFromToken`). Web login also needs `redirect` and a secret.

### 3. Verify tokens from your app

The app gets an **identity token** from Apple's sign-in, for example `credential.identityToken` on iOS, and sends it to your API:

```php
$user = Socialite::driver('apple')->getUserFromToken($request->identity_token);

$user->getId();                          // Apple's stable user ID ("sub")
$user->getEmail();                       // may be a private relay address
$user->attributes['email_verified'];     // bool
$user->attributes['is_private_email'];   // bool
$user->attributes['provider'];           // "apple"
```

The token's signature is checked against Apple's public keys, which are cached for a day. Its issuer, audience and expiry are checked too. An invalid token throws `UnexpectedValueException`; return a 401 when you catch it.

Apple puts the user's **name** in the identity token **only on the first sign-in**, and never in later ones. Send it from the app on that first sign-in as a `user` field, e.g. `{"name": {"firstName": "Jane", "lastName": "Appleseed"}}`. The package reads it from the request, and `getName()` returns it. Save it then, because Apple won't send it again.

### 4. Web login

Apple sends the user back to your callback URL with a **POST** request, so:

1. Register the callback as a POST route:

   ```php
   Route::get('/auth/apple/redirect', fn () => Socialite::driver('apple')->redirect());

   Route::post('/auth/apple/callback', function () {
       $appleUser = Socialite::driver('apple')->user();

       $appleUser->getId();
       $appleUser->getName();                // only on the first login
       $appleUser->getEmail();
       $appleUser->token;                    // access token
       $appleUser->refreshToken;
       $appleUser->attributes['id_token'];
       // ...
   });
   ```

2. Exclude the callback from CSRF protection. Apple can't send your CSRF token.

   Laravel 11 and 12, in `bootstrap/app.php`:

   ```php
   ->withMiddleware(function (Middleware $middleware) {
       $middleware->validateCsrfTokens(except: ['auth/apple/callback']);
   })
   ```

   Laravel 8, 9 and 10, in `app/Http/Middleware/VerifyCsrfToken.php`:

   ```php
   protected $except = ['auth/apple/callback'];
   ```

3. Handle the session cookie. Apple's POST comes from another site, so browsers don't send a `SameSite=Lax` session cookie with it. Socialite then can't find the state it saved and throws `InvalidStateException`. Choose one fix:

   - Use stateless mode on both routes: `Socialite::driver('apple')->stateless()->redirect()` and `->stateless()->user()`.
   - Or set `SESSION_SAME_SITE=none` and `SESSION_SECURE_COOKIE=true` in `.env`, which applies to your whole app.

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

### Security

If you discover any security related issues, please email hafijur300000@gmail.com instead of using the issue tracker.

## Credits

- [Hafijur Rahman](https://github.com/hapasoft)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
