<?php

namespace App\Services\Google;

/**
 * Transport seam over google/apiclient.
 *
 * All vendor specifics live behind this interface (mirrors the OllamaClient
 * convention). Tests bind fakes here: Http::fake() cannot intercept
 * google/apiclient because it uses Guzzle internally.
 */
interface GoogleOAuthClient
{
    /**
     * Build the Google consent URL carrying the CSRF state parameter.
     * $redirectUri overrides services.google.redirect (the phone's flow
     * returns to /mobile/google/callback on the Tailscale address).
     */
    public function authorizationUrl(string $state, ?string $redirectUri = null): string;

    /**
     * Exchange an OAuth authorization code for tokens.
     *
     * The id_token (openid + email scopes) carries the account's email.
     *
     * @return array{access_token: string, refresh_token?: string, expires_in: int, scope?: string, id_token?: string}
     *
     * @throws GoogleApiException on transport or Google API failure
     */
    public function exchangeCode(string $code, ?string $redirectUri = null): array;

    /**
     * Exchange a refresh token for a fresh access token.
     *
     * @return array{access_token: string, expires_in: int, scope?: string}
     *
     * @throws GoogleApiException on transport or Google API failure
     */
    public function refresh(string $refreshToken): array;
}
