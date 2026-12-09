<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Fixtures\Security;

use Lcobucci\JWT\Configuration;

/**
 * Fixture giving the plaintext-transport, timing-safe-comparison and JWT verify-bypass rules one finding each in the default corpus.
 */
final class TransportAndTokenChecksFixture
{
    /**
     * Fetches a feed from a remote host over plain http://.
     *
     * @return string|false - Feed body, or false when the read fails.
     */
    public function feed(): string|false
    {
        return file_get_contents('http://feeds.example.org/rss');
    }

    /**
     * Compares a webhook's HMAC with === instead of hash_equals().
     *
     * @param string $body - Webhook request body.
     * @param string $given - Signature the sender supplied.
     * @param string $secret - Shared webhook secret.
     *
     * @return bool - Whether the signatures match.
     */
    public function webhook(string $body, string $given, string $secret): bool
    {
        return hash_hmac('sha256', $body, $secret) === $given;
    }

    /**
     * Builds a JWT configuration that accepts unsigned tokens.
     *
     * @return Configuration - Configuration with the unsecured signer.
     */
    public function tokens(): Configuration
    {
        return Configuration::forUnsecuredSigner();
    }
}
