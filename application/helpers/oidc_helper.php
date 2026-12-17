<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author		InvoicePlane Developers & Contributors
 * @copyright	Copyright (c) 2012 - 2018 InvoicePlane.com
 * @license		https://invoiceplane.com/license.txt
 * @link		https://invoiceplane.com
 */

use Jumbojett\OpenIDConnectClient;

const OIDC_ALLOWED_ALGS = ['RS256', 'RS384', 'RS512', 'PS256', 'PS512'];
const OIDC_LEEWAY       = 60;

/**
 * OIDC provider settings, read only from OIDC_ISSUER, OIDC_CLIENT_ID and OIDC_CLIENT_SECRET.
 * Returns null when OIDC is not configured.
 */
function oidc_config(): ?array
{
    $config = [];
    foreach (['issuer' => 'OIDC_ISSUER', 'client_id' => 'OIDC_CLIENT_ID', 'client_secret' => 'OIDC_CLIENT_SECRET'] as $key => $env_key) {
        $value = (string) ((function_exists('env') ? env($env_key) : null) ?: getenv($env_key));
        if ($value === '') {
            return null;
        }

        $config[$key] = $value;
    }

    return $config;
}

function oidc_enabled(): bool
{
    return oidc_config() !== null;
}

function oidc_client(): OpenIDConnectClient
{
    $config = oidc_config();
    if (parse_url($config['issuer'], PHP_URL_SCHEME) !== 'https' && ENVIRONMENT !== 'development') {
        throw new Jumbojett\OpenIDConnectClientException('OIDC_ISSUER must use https');
    }

    $client = new OpenIDConnectClient($config['issuer'], $config['client_id'], $config['client_secret']);
    $client->setRedirectURL(site_url('sessions/oidc_login'));
    $client->addScope(['openid', 'email', 'profile']);
    // Re-authenticate at the provider so signing out of InvoicePlane is not undone by the provider's session.
    $client->addAuthParam(['max_age' => '0']);

    return $client;
}

/**
 * Validates the standard ID token claims against the configured provider.
 */
function oidc_claims_valid(object $claims, string $issuer, string $client_id, int $now): bool
{
    $audience = (array) ($claims->aud ?? []);

    return isset($claims->iss, $claims->sub, $claims->exp, $claims->email)
        && rtrim((string) $claims->iss, '/') === rtrim($issuer, '/')
        && in_array($client_id, $audience, true)
        && (count($audience) === 1 || ($claims->azp ?? null) === $client_id)
        && (string) $claims->sub !== ''
        && is_int($claims->exp) && $claims->exp > $now - OIDC_LEEWAY
        && ( ! isset($claims->nbf) || (is_int($claims->nbf) && $claims->nbf <= $now + OIDC_LEEWAY))
        && ( ! isset($claims->iat) || (is_int($claims->iat) && $claims->iat <= $now + OIDC_LEEWAY))
        && ($claims->email_verified ?? false) === true
        && filter_var($claims->email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Returns the claims of an ID token (asymmetric signature algorithm only) when they are valid
 * for the configured provider, null otherwise. The signature itself is verified against the
 * provider's JWKS by OpenIDConnectClient::authenticate() when the token is received.
 */
function oidc_validated_claims(string $id_token, ?array $config = null, ?int $now = null): ?object
{
    $config ??= oidc_config();
    $parts = explode('.', $id_token);
    if ($config === null || count($parts) !== 3) {
        return null;
    }

    $header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), false);
    $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), false);
    if ( ! is_object($header) || ! is_object($claims) || ! in_array($header->alg ?? null, OIDC_ALLOWED_ALGS, true)) {
        return null;
    }

    return oidc_claims_valid($claims, $config['issuer'], $config['client_id'], $now ?? time()) ? $claims : null;
}

/**
 * The active InvoicePlane user identified by the validated claims of the signed-in OIDC ID token.
 */
function oidc_identity(): ?object
{
    static $identities = [];

    $CI       = &get_instance();
    $id_token = (string) $CI->session->userdata('oidc_id_token');
    if ($id_token === '') {
        return null;
    }

    if ( ! array_key_exists($id_token, $identities)) {
        $claims = oidc_validated_claims($id_token);
        $user   = $claims === null ? null : $CI->db
            ->select('user_id, user_type')
            ->where('user_email', $claims->email)
            ->where('user_active', 1)
            ->get('ip_users')
            ->row();

        $identities[$id_token] = $user ?: null;
    }

    return $identities[$id_token];
}

/**
 * Id of the signed-in user: from validated OIDC token claims when OIDC is configured,
 * otherwise from the password login.
 */
function current_user_id(): ?int
{
    if (oidc_enabled()) {
        $identity = oidc_identity();

        return $identity ? (int) $identity->user_id : null;
    }

    $session = get_instance()->session;
    if ($session->userdata('oidc_id_token')) {
        return null;
    }

    $user_id = $session->userdata('user_id');

    return $user_id ? (int) $user_id : null;
}

/**
 * Type (1 = admin, 2 = guest) of the signed-in user, resolved like current_user_id().
 */
function current_user_type(): ?int
{
    if (oidc_enabled()) {
        $identity = oidc_identity();

        return $identity ? (int) $identity->user_type : null;
    }

    $session = get_instance()->session;
    if ($session->userdata('oidc_id_token')) {
        return null;
    }

    $user_type = $session->userdata('user_type');

    return $user_type ? (int) $user_type : null;
}
