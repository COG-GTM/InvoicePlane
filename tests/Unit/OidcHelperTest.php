<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../application/helpers/oidc_helper.php';

final class OidcHelperTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private const CONFIG = [
        'issuer'        => 'https://idp.example.test/realms/ip',
        'client_id'     => 'invoiceplane',
        'client_secret' => 'unused-in-tests',
    ];

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function invalidClaims(): array
    {
        return [
            'wrong issuer'           => [['iss' => 'https://evil.example.test']],
            'wrong audience'         => [['aud' => 'other-client']],
            'multi aud without azp'  => [['aud' => ['invoiceplane', 'other-client']]],
            'expired'                => [['exp' => self::NOW - 120]],
            'not yet valid'          => [['nbf' => self::NOW + 600]],
            'issued in the future'   => [['iat' => self::NOW + 600]],
            'empty subject'          => [['sub' => '']],
            'unverified email'       => [['email_verified' => false]],
            'email_verified as text' => [['email_verified' => 'true']],
            'invalid email'          => [['email' => 'not-an-email']],
        ];
    }

    #[Test]
    public function it_is_disabled_without_oidc_env_vars(): void
    {
        putenv('OIDC_ISSUER');
        putenv('OIDC_CLIENT_ID');
        putenv('OIDC_CLIENT_SECRET');

        $this->assertNull(oidc_config());
        $this->assertFalse(oidc_enabled());
    }

    #[Test]
    public function it_reads_config_from_env_vars(): void
    {
        putenv('OIDC_ISSUER=' . self::CONFIG['issuer']);
        putenv('OIDC_CLIENT_ID=' . self::CONFIG['client_id']);
        putenv('OIDC_CLIENT_SECRET=' . self::CONFIG['client_secret']);

        try {
            $this->assertSame(self::CONFIG, oidc_config());
        } finally {
            putenv('OIDC_ISSUER');
            putenv('OIDC_CLIENT_ID');
            putenv('OIDC_CLIENT_SECRET');
        }
    }

    #[Test]
    public function it_accepts_valid_claims(): void
    {
        $this->assertNotNull(oidc_validated_claims($this->token($this->claims()), self::CONFIG, self::NOW));
    }

    #[Test]
    public function it_accepts_an_issuer_with_a_trailing_slash(): void
    {
        $claims = $this->claims(['iss' => self::CONFIG['issuer'] . '/']);

        $this->assertNotNull(oidc_validated_claims($this->token($claims), self::CONFIG, self::NOW));
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidClaims')]
    public function it_rejects_invalid_claims(array $override): void
    {
        $this->assertNull(oidc_validated_claims($this->token($this->claims($override)), self::CONFIG, self::NOW));
    }

    #[Test]
    public function it_accepts_multiple_audiences_when_azp_is_the_client(): void
    {
        $claims = $this->claims(['aud' => ['invoiceplane', 'other-client'], 'azp' => 'invoiceplane']);

        $this->assertNotNull(oidc_validated_claims($this->token($claims), self::CONFIG, self::NOW));
    }

    #[Test]
    public function it_rejects_symmetric_and_unsigned_tokens(): void
    {
        $this->assertNull(oidc_validated_claims($this->token($this->claims(), 'HS256'), self::CONFIG, self::NOW));
        $this->assertNull(oidc_validated_claims($this->token($this->claims(), 'none'), self::CONFIG, self::NOW));
    }

    #[Test]
    public function it_rejects_malformed_tokens(): void
    {
        $this->assertNull(oidc_validated_claims('', self::CONFIG, self::NOW));
        $this->assertNull(oidc_validated_claims('a.b', self::CONFIG, self::NOW));
        $this->assertNull(oidc_validated_claims('a.b.c', self::CONFIG, self::NOW));
    }

    #[Test]
    public function it_rejects_tokens_when_oidc_is_not_configured(): void
    {
        $this->assertNull(oidc_validated_claims($this->token($this->claims()), null, self::NOW));
    }

    private function claims(array $override = []): array
    {
        return array_merge([
            'iss'            => self::CONFIG['issuer'],
            'aud'            => self::CONFIG['client_id'],
            'sub'            => 'user-123',
            'email'          => 'admin@example.test',
            'email_verified' => true,
            'iat'            => self::NOW - 10,
            'exp'            => self::NOW + 300,
        ], $override);
    }

    private function token(array $claims, string $alg = 'RS256'): string
    {
        $encode = static fn (array $part): string => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');

        return $encode(['alg' => $alg, 'typ' => 'JWT']) . '.' . $encode($claims) . '.signature';
    }
}
