<?php

namespace Hapasoft\ExtendSocialite\Providers;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Hapasoft\ExtendSocialite\Traits\SocialProviderTrait;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;
use Throwable;
use UnexpectedValueException;

class ExtendAppleProvider extends AbstractProvider implements ProviderInterface
{
    use SocialProviderTrait;

    public const URL = 'https://appleid.apple.com';

    protected const KEYS_CACHE_KEY = 'extend-socialite.apple.keys';

    protected $provider = 'apple';

    /**
     * The scopes being requested.
     *
     * @var array
     */
    protected $scopes = ['name', 'email'];

    /**
     * The separating character for the requested scopes.
     *
     * @var string
     */
    protected $scopeSeparator = ' ';

    /**
     * The type of the encoding in the query.
     *
     * @var int
     */
    protected $encodingType = PHP_QUERY_RFC3986;

    /**
     * Apple developer Team ID, used to generate the client secret.
     */
    protected ?string $teamId = null;

    /**
     * ID of the "Sign in with Apple" private key, used to generate the client secret.
     */
    protected ?string $keyId = null;

    /**
     * The "Sign in with Apple" private key (.p8 contents or a path to the file).
     */
    protected ?string $privateKey = null;

    /**
     * Extra client IDs accepted as the identity token audience (e.g. iOS bundle IDs).
     */
    protected array $allowedClientIds = [];

    /**
     * Apply the Apple specific configuration.
     */
    public function setAppleConfig(array $config): static
    {
        $this->teamId = ($config['team_id'] ?? null) ?: null;
        $this->keyId = ($config['key_id'] ?? null) ?: null;
        $this->privateKey = ($config['private_key'] ?? null) ?: null;

        $allowed = $config['allowed_client_ids'] ?? [];
        if (is_string($allowed)) {
            $allowed = explode(',', $allowed);
        }
        $this->allowedClientIds = array_values(array_filter(array_map('trim', (array) $allowed)));

        return $this;
    }

    /**
     * {@inheritdoc}
     */
    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase(self::URL . '/auth/authorize', $state);
    }

    /**
     * {@inheritdoc}
     */
    protected function getCodeFields($state = null)
    {
        $fields = parent::getCodeFields($state);

        // Apple requires form_post whenever name or email scopes are requested.
        if (! empty($this->scopes)) {
            $fields['response_mode'] = 'form_post';
        }

        return $fields;
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenUrl()
    {
        return self::URL . '/auth/token';
    }

    /**
     * {@inheritdoc}
     */
    protected function getTokenFields($code)
    {
        $fields = parent::getTokenFields($code);
        $fields['client_secret'] = $this->getClientSecret();

        return $fields;
    }

    /**
     * {@inheritdoc}
     */
    protected function getRefreshTokenResponse($refreshToken)
    {
        $this->clientSecret = $this->getClientSecret();

        return parent::getRefreshTokenResponse($refreshToken);
    }

    /**
     * {@inheritdoc}
     */
    public function user()
    {
        if ($this->user) {
            return $this->user;
        }

        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        $response = $this->getAccessTokenResponse($this->getCode());

        $idToken = Arr::get($response, 'id_token');
        if (empty($idToken)) {
            throw new UnexpectedValueException('Apple did not return an id_token: ' . json_encode($response));
        }

        $this->user = $this->mapUserToObject($this->getUserByToken($idToken));
        $this->user->attributes['id_token'] = $idToken;

        return $this->user->setToken(Arr::get($response, 'access_token'))
            ->setRefreshToken(Arr::get($response, 'refresh_token'))
            ->setExpiresIn(Arr::get($response, 'expires_in'))
            ->setApprovedScopes(explode($this->scopeSeparator, Arr::get($response, 'scope', '')));
    }

    /**
     * Apple has no user info endpoint: the user is read from the verified identity token (id_token).
     *
     * {@inheritdoc}
     */
    protected function getUserByToken($token)
    {
        $claims = $this->verifyIdentityToken($token);

        // Apple sends the user's name (and email) only on the first authorization,
        // as a "user" request field, never inside the identity token.
        $user = $this->request->input('user');
        if (is_string($user)) {
            $user = json_decode($user, true);
        }

        if (is_array($user)) {
            $claims['name'] = $claims['name'] ?? Arr::get($user, 'name');
            $claims['email'] = $claims['email'] ?? Arr::get($user, 'email');
        }

        return $claims;
    }

    /**
     * {@inheritdoc}
     */
    protected function mapUserToObject(array $user)
    {
        $name = Arr::get($user, 'name');
        if (is_array($name)) {
            $name = trim(implode(' ', array_filter([
                Arr::get($name, 'firstName'),
                Arr::get($name, 'lastName'),
            ])));
        }

        return (new User)->setRaw($user)->map([
            'id' => $user['sub'],
            'nickname' => null,
            'name' => $name ?: null,
            'email' => $user['email'] ?? null,
            'avatar' => null,
            'email_verified' => filter_var($user['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'is_private_email' => filter_var($user['is_private_email'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /**
     * Verify the identity token signature and claims and return its payload.
     *
     * @throws \UnexpectedValueException
     */
    public function verifyIdentityToken(string $token): array
    {
        $kid = $this->getTokenKeyId($token);

        $keys = $this->getApplePublicKeys();
        if (! isset($keys[$kid])) {
            // Apple rotated its keys: refresh the cached set once.
            $keys = $this->getApplePublicKeys(true);
        }

        try {
            $payload = (array) JWT::decode($token, $keys);
        } catch (Throwable $e) {
            throw new UnexpectedValueException('Invalid Apple identity token: ' . $e->getMessage(), 0, $e);
        }

        if (($payload['iss'] ?? null) !== self::URL) {
            throw new UnexpectedValueException('Invalid Apple identity token: wrong issuer.');
        }

        $audiences = array_filter(array_merge([$this->clientId], $this->allowedClientIds));
        if (! in_array($payload['aud'] ?? null, $audiences, true)) {
            throw new UnexpectedValueException('Invalid Apple identity token: audience does not match the configured client_id.');
        }

        if (empty($payload['sub'])) {
            throw new UnexpectedValueException('Invalid Apple identity token: missing subject.');
        }

        return $payload;
    }

    /**
     * Read the "kid" header of a JWT without verifying it.
     */
    protected function getTokenKeyId(string $token): string
    {
        $segments = explode('.', $token);
        if (count($segments) !== 3) {
            throw new UnexpectedValueException('Invalid Apple identity token: malformed JWT.');
        }

        $header = json_decode(JWT::urlsafeB64Decode($segments[0]), true);
        if (! is_array($header) || empty($header['kid'])) {
            throw new UnexpectedValueException('Invalid Apple identity token: missing key id.');
        }

        return $header['kid'];
    }

    /**
     * Get Apple's public signing keys, cached for a day.
     *
     * @return array<string, \Firebase\JWT\Key>
     */
    protected function getApplePublicKeys(bool $refresh = false): array
    {
        $fetch = function () {
            $response = $this->getHttpClient()->get(self::URL . '/auth/keys');

            return json_decode((string) $response->getBody(), true);
        };

        try {
            if ($refresh) {
                Cache::forget(self::KEYS_CACHE_KEY);
            }
            $jwks = Cache::remember(self::KEYS_CACHE_KEY, 86400, $fetch);
        } catch (Throwable $e) {
            // No usable cache store: fetch directly.
            $jwks = $fetch();
        }

        if (! is_array($jwks) || empty($jwks['keys'])) {
            throw new UnexpectedValueException('Could not fetch Apple public keys.');
        }

        return JWK::parseKeySet($jwks, 'RS256');
    }

    /**
     * The client secret: a JWT signed with the Apple private key, or a pre-generated one from the config.
     *
     * @throws \InvalidArgumentException
     */
    protected function getClientSecret(): string
    {
        if ($this->teamId && $this->keyId && $this->privateKey) {
            $now = time();

            return JWT::encode([
                'iss' => $this->teamId,
                'iat' => $now,
                'exp' => $now + 3600,
                'aud' => self::URL,
                'sub' => $this->clientId,
            ], $this->getPrivateKeyContents(), 'ES256', $this->keyId);
        }

        if (! empty($this->clientSecret)) {
            return $this->clientSecret;
        }

        throw new InvalidArgumentException(
            'The apple client_secret, or team_id, key_id and private_key, must be set on services config.'
        );
    }

    /**
     * The private key contents, whether the config holds the key itself or a path to it.
     */
    protected function getPrivateKeyContents(): string
    {
        $key = $this->privateKey;

        if (! str_contains($key, '-----BEGIN')) {
            if (! is_file($key)) {
                throw new InvalidArgumentException('The apple private_key must be the .p8 key contents or a path to the file.');
            }
            $key = file_get_contents($key);
        }

        // Keys stored on one line in .env use literal "\n".
        return str_replace('\n', "\n", trim($key));
    }
}
