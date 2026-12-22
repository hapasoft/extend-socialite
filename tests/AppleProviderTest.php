<?php

namespace Hapasoft\ExtendSocialite\Tests;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Hapasoft\ExtendSocialite\ExtendSocialiteServiceProvider;
use Hapasoft\ExtendSocialite\Providers\ExtendAppleProvider;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Orchestra\Testbench\TestCase;
use UnexpectedValueException;

class AppleProviderTest extends TestCase
{
    protected array $history = [];

    protected function getPackageProviders($app)
    {
        return [SocialiteServiceProvider::class, ExtendSocialiteServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('services.apple', [
            'client_id' => 'com.example.web',
            'redirect' => 'https://example.com/auth/apple/callback',
            'team_id' => 'TEAM123456',
            'key_id' => 'KEY1234567',
            'private_key' => __DIR__ . '/fixtures/apple-private.p8',
            'allowed_client_ids' => 'com.example.ios, com.example.other',
        ]);
    }

    public function test_driver_resolves_to_the_apple_provider()
    {
        $this->assertInstanceOf(ExtendAppleProvider::class, Socialite::driver('apple'));
    }

    public function test_redirect_uses_form_post_and_name_email_scopes()
    {
        $url = Socialite::driver('apple')->stateless()->redirect()->getTargetUrl();

        $this->assertStringStartsWith('https://appleid.apple.com/auth/authorize?', $url);
        $this->assertStringContainsString('response_mode=form_post', $url);
        $this->assertStringContainsString('scope=name%20email', $url);
        $this->assertStringContainsString('client_id=com.example.web', $url);
    }

    public function test_get_user_from_identity_token()
    {
        $provider = $this->provider([$this->keysResponse()]);
        $token = $this->identityToken(['email' => 'jane@privaterelay.appleid.com', 'is_private_email' => 'true']);

        $user = $provider->getUserFromToken($token);

        $this->assertSame('001234.abcdef', $user->getId());
        $this->assertSame('jane@privaterelay.appleid.com', $user->getEmail());
        $this->assertSame('apple', $user->attributes['provider']);
        $this->assertSame($token, $user->token);
        $this->assertTrue($user->attributes['is_private_email']);
        $this->assertTrue($user->attributes['email_verified']);
    }

    public function test_identity_token_from_an_allowed_ios_bundle_id_is_accepted()
    {
        $provider = $this->provider([$this->keysResponse()]);

        $user = $provider->getUserFromToken($this->identityToken(['aud' => 'com.example.ios']));

        $this->assertSame('001234.abcdef', $user->getId());
    }

    public function test_get_user_from_token_reads_the_name_sent_by_the_app()
    {
        $request = Request::create('/api/auth/apple', 'POST', [
            'user' => ['name' => ['firstName' => 'Jane', 'lastName' => 'Appleseed']],
        ]);

        $user = $this->provider([$this->keysResponse()], $request)->getUserFromToken($this->identityToken());

        $this->assertSame('Jane Appleseed', $user->getName());
    }

    public function test_private_key_contents_on_one_line_with_escaped_newlines()
    {
        config(['services.apple.private_key' => str_replace("\n", '\n', $this->fixture('apple-private.p8'))]);

        $provider = $this->provider([
            new Response(200, [], json_encode(['access_token' => 'a', 'id_token' => $this->identityToken()])),
            $this->keysResponse(),
        ], Request::create('/auth/apple/callback', 'POST', ['code' => 'auth-code']));

        $provider->stateless()->user();

        parse_str((string) $this->history[0]['request']->getBody(), $fields);
        $secret = (array) JWT::decode($fields['client_secret'], new Key($this->fixture('apple-public.pem'), 'ES256'));
        $this->assertSame('TEAM123456', $secret['iss']);
    }

    public function test_identity_token_for_another_app_is_rejected()
    {
        $this->expectException(UnexpectedValueException::class);

        $this->provider([$this->keysResponse()])
            ->getUserFromToken($this->identityToken(['aud' => 'com.attacker.app']));
    }

    public function test_identity_token_with_wrong_issuer_is_rejected()
    {
        $this->expectException(UnexpectedValueException::class);

        $this->provider([$this->keysResponse()])
            ->getUserFromToken($this->identityToken(['iss' => 'https://evil.example.com']));
    }

    public function test_expired_identity_token_is_rejected()
    {
        $this->expectException(UnexpectedValueException::class);

        $this->provider([$this->keysResponse()])
            ->getUserFromToken($this->identityToken(['exp' => time() - 60]));
    }

    public function test_identity_token_signed_with_an_unknown_key_is_rejected()
    {
        $this->expectException(UnexpectedValueException::class);

        $token = JWT::encode($this->claims(), $this->fixture('rsa-other.pem'), 'RS256', 'apple-test-key');

        $this->provider([$this->keysResponse()])->getUserFromToken($token);
    }

    public function test_web_callback_exchanges_the_code_and_reads_the_first_login_name()
    {
        $idToken = $this->identityToken(['email' => 'jane@example.com']);
        $provider = $this->provider([
            new Response(200, [], json_encode([
                'access_token' => 'apple-access-token',
                'refresh_token' => 'apple-refresh-token',
                'expires_in' => 3600,
                'id_token' => $idToken,
            ])),
            $this->keysResponse(),
        ], Request::create('/auth/apple/callback', 'POST', [
            'code' => 'auth-code',
            'user' => json_encode(['name' => ['firstName' => 'Jane', 'lastName' => 'Appleseed']]),
        ]));

        $user = $provider->stateless()->user();

        $this->assertSame('001234.abcdef', $user->getId());
        $this->assertSame('Jane Appleseed', $user->getName());
        $this->assertSame('jane@example.com', $user->getEmail());
        $this->assertSame('apple-access-token', $user->token);
        $this->assertSame('apple-refresh-token', $user->refreshToken);
        $this->assertSame($idToken, $user->attributes['id_token']);

        // The client secret sent to Apple is an ES256 JWT signed with the configured key.
        parse_str((string) $this->history[0]['request']->getBody(), $fields);
        $this->assertSame('auth-code', $fields['code']);
        $secret = (array) JWT::decode($fields['client_secret'], new Key($this->fixture('apple-public.pem'), 'ES256'));
        $this->assertSame('TEAM123456', $secret['iss']);
        $this->assertSame('com.example.web', $secret['sub']);
        $this->assertSame('https://appleid.apple.com', $secret['aud']);
    }

    public function test_static_client_secret_is_used_when_no_private_key_is_configured()
    {
        config(['services.apple' => [
            'client_id' => 'com.example.web',
            'client_secret' => 'pre-generated-secret',
            'redirect' => 'https://example.com/auth/apple/callback',
        ]]);

        $provider = $this->provider([
            new Response(200, [], json_encode(['access_token' => 'a', 'id_token' => $this->identityToken()])),
            $this->keysResponse(),
        ], Request::create('/auth/apple/callback', 'POST', ['code' => 'auth-code']));

        $provider->stateless()->user();

        parse_str((string) $this->history[0]['request']->getBody(), $fields);
        $this->assertSame('pre-generated-secret', $fields['client_secret']);
    }

    public function test_code_exchange_without_any_secret_throws()
    {
        config(['services.apple' => ['client_id' => 'com.example.web', 'redirect' => 'https://example.com/cb']]);
        $this->expectException(InvalidArgumentException::class);

        $this->provider([], Request::create('/cb', 'POST', ['code' => 'auth-code']))->stateless()->user();
    }

    public function test_missing_client_id_throws()
    {
        config(['services.apple' => []]);
        $this->expectException(InvalidArgumentException::class);

        Socialite::driver('apple');
    }

    protected function provider(array $responses, ?Request $request = null): ExtendAppleProvider
    {
        if ($request) {
            $this->app->instance('request', $request);
        }

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        // Resolve a fresh driver so it picks up the current config and request.
        Socialite::forgetDrivers();

        return Socialite::driver('apple')->setHttpClient(new Client(['handler' => $stack]));
    }

    protected function claims(array $overrides = []): array
    {
        return array_merge([
            'iss' => 'https://appleid.apple.com',
            'aud' => 'com.example.web',
            'exp' => time() + 600,
            'iat' => time(),
            'sub' => '001234.abcdef',
            'email_verified' => 'true',
        ], $overrides);
    }

    protected function identityToken(array $overrides = []): string
    {
        return JWT::encode($this->claims($overrides), $this->fixture('rsa-private.pem'), 'RS256', 'apple-test-key');
    }

    protected function keysResponse(): Response
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->fixture('rsa-private.pem')))['rsa'];

        return new Response(200, [], json_encode(['keys' => [[
            'kty' => 'RSA',
            'kid' => 'apple-test-key',
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => rtrim(strtr(base64_encode($details['n']), '+/', '-_'), '='),
            'e' => rtrim(strtr(base64_encode($details['e']), '+/', '-_'), '='),
        ]]]));
    }

    protected function fixture(string $name): string
    {
        return file_get_contents(__DIR__ . '/fixtures/' . $name);
    }
}
