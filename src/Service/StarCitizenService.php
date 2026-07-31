<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Star Citizen API client (portal-side).
 *
 * Uses the public Star Citizen API (https://api.starcitizen-api.com/) to:
 *  - verify that an org slug exists during registration (checkSlug)
 *  - fetch org branding data (name, logo) for provisioning containers
 *
 * The API key (STAR_CITIZEN_API_ID) is stored in portal/.env and passed as
 * the first path segment of every request URL:
 *   GET https://api.starcitizen-api.com/{apiId}/v1/auto/organization/{slug}
 *
 * Uses raw cURL (the portal does not depend on Guzzle). The HTTP pattern
 * mirrors DiscordOAuthService::apiRequest().
 */
class StarCitizenService
{
    private const API_BASE = 'https://api.starcitizen-api.com/';

    /**
     * Fetch organization data by slug (SID) from the Star Citizen API.
     *
     * @param string $slug Org slug (SID), e.g. "PROTECTORA"
     * @return array|null  Org data array with keys: name, image, rank, stars, sid;
     *                     null if the org does not exist or the API is unavailable.
     */
    public function fetchOrganization(string $slug): ?array
    {
        $apiId = $_ENV['STAR_CITIZEN_API_ID'] ?? '';
        if ($apiId === '' || $slug === '') {
            return null;
        }

        $url = self::API_BASE . rawurlencode($apiId) . '/v1/auto/organization/' . rawurlencode($slug);
        $decoded = $this->httpGetJson($url);

        if (!is_array($decoded)) {
            return null;
        }

        // API returns {"success": 1, "data": { ... org object ... }}
        if (!isset($decoded['success']) || (int)$decoded['success'] !== 1) {
            return null;
        }

        $data = $decoded['data'] ?? null;
        if (!is_array($data)) {
            return null;
        }

        return [
            'sid'   => (string)($data['sid'] ?? $slug),
            'name'  => (string)($data['name'] ?? ''),
            'logo'  => (string)($data['logo'] ?? ''),
            'banner' => (string)($data['banner'] ?? ''),
        ];
    }

    /**
     * Check if an org slug exists in the Star Citizen API.
     *
     * @param string $slug Org slug
     * @return array{exists: bool, name: string|null}
     */
    public function checkSlug(string $slug): array
    {
        $org = $this->fetchOrganization($slug);
        if ($org === null) {
            return ['exists' => false, 'name' => null];
        }

        return ['exists' => true, 'name' => $org['name'] ?? null];
    }

    /**
     * Download the org logo, convert to PNG, and generate a favicon.ico.
     *
     * Returns an array with temporary local file paths, or nulls on failure.
     * The caller (ProvisioningService) is responsible for copying these into
     * the container via docker cp.
     *
     * @param string $slug    Org slug (used for the logo filename)
     * @return array{logo_path: ?string, favicon_path: ?string, org_name: string}
     */
    public function downloadAndPrepareBranding(string $slug): array
    {
        $result = ['logo_path' => null, 'favicon_path' => null, 'org_name' => ''];

        $org = $this->fetchOrganization($slug);
        if ($org === null) {
            return $result;
        }

        $result['org_name'] = $org['name'];

        $logoTmpPath = $this->downloadLogoAsPng($org['logo'] ?? '', $slug);
        if ($logoTmpPath !== null) {
            $result['logo_path'] = $logoTmpPath;
            $faviconTmpPath = $this->generateFavicon($logoTmpPath);
            if ($faviconTmpPath !== null) {
                $result['favicon_path'] = $faviconTmpPath;
            }
        }

        return $result;
    }

    /**
     * Download the org logo image and convert it to PNG (always .png for a
     * predictable path: org_logo_{slug}.png).
     *
     * @param string $imgUrl Logo URL (may be relative to robertsspaceindustries.com)
     * @param string $slug   Org slug (for the filename)
     * @return string|null   Temporary file path, or null on failure
     */
    private function downloadLogoAsPng(string $imgUrl, string $slug): ?string
    {
        if ($imgUrl === '') {
            return null;
        }

        // Relative URLs from the RSI site need the full origin
        if (str_starts_with($imgUrl, '/')) {
            $imgUrl = 'https://robertsspaceindustries.com' . $imgUrl;
        }

        $rawData = $this->httpGetRaw($imgUrl);
        if ($rawData === null) {
            return null;
        }

        // Save raw image to a temp file, then convert to PNG via GD
        $rawTmp = tempnam(sys_get_temp_dir(), 'sc_logo_');
        if ($rawTmp === false) {
            return null;
        }
        file_put_contents($rawTmp, $rawData);

        $sourceImage = @imagecreatefromstring($rawData);
        @unlink($rawTmp);

        if ($sourceImage === false) {
            return null;
        }

        // Convert to PNG
        $pngTmp = tempnam(sys_get_temp_dir(), 'sc_png_');
        if ($pngTmp === false) {
            imagedestroy($sourceImage);
            return null;
        }

        // imagepng needs a .png extension to work reliably on some systems;
        // rename the tempnam file
        $pngPath = $pngTmp . '.png';
        // Preserve alpha transparency (RSI logos are PNG with transparency)
        imagealphablending($sourceImage, false);
        imagesavealpha($sourceImage, true);
        imagepng($sourceImage, $pngPath, 0); // level 0 = no compression, lossless
        imagedestroy($sourceImage);
        @unlink($pngTmp);

        return $pngPath;
    }

    /**
     * Generate a 64×64 favicon.ico (PNG format) from a logo image.
     *
     * @param string $logoPath Path to a readable image file (PNG/JPG/GIF/WebP)
     * @return string|null     Temporary file path to the favicon, or null on failure
     */
    private function generateFavicon(string $logoPath): ?string
    {
        $imgString = @file_get_contents($logoPath);
        if ($imgString === false) {
            return null;
        }

        $sourceImage = @imagecreatefromstring($imgString);
        if ($sourceImage === false) {
            return null;
        }

        $favSize = 64;
        $favicon = imagecreatetruecolor($favSize, $favSize);
        imagealphablending($favicon, false);
        imagesavealpha($favicon, true);
        $transparent = imagecolorallocatealpha($favicon, 255, 255, 255, 127);
        imagefilledrectangle($favicon, 0, 0, $favSize, $favSize, $transparent);

        $width  = imagesx($sourceImage);
        $height = imagesy($sourceImage);

        imagecopyresampled($favicon, $sourceImage, 0, 0, 0, 0, $favSize, $favSize, $width, $height);

        $favTmp = tempnam(sys_get_temp_dir(), 'sc_fav_');
        if ($favTmp === false) {
            imagedestroy($favicon);
            imagedestroy($sourceImage);
            return null;
        }

        $favPath = $favTmp . '.ico';
        imagesavealpha($favicon, true);
        imagepng($favicon, $favPath, 0); // level 0 = no compression, lossless
        imagedestroy($favicon);
        imagedestroy($sourceImage);
        @unlink($favTmp);

        return $favPath;
    }

    /**
     * Perform an HTTP GET request and decode the JSON response.
     *
     * @param string $url Full URL
     * @return array|null Decoded JSON array, or null on failure
     */
    private function httpGetJson(string $url): ?array
    {
        $body = $this->httpGetRaw($url, ['Accept: application/json']);
        if ($body === null) {
            return null;
        }

        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Perform an HTTP GET request and return the raw response body.
     *
     * Uses cURL when available, with a file_get_contents + stream context fallback.
     *
     * @param string $url     Full URL
     * @param array  $headers Optional HTTP headers
     * @return string|null    Raw response body, or null on failure
     */
    private function httpGetRaw(string $url, array $headers = []): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            if ($headers !== []) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            }

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($response === false || $httpCode < 200 || $httpCode >= 300) {
                error_log('StarCitizenService: HTTP ' . $httpCode . ' for ' . $url
                    . ($curlErr !== '' ? ' curl_err=' . $curlErr : ''));
                return null;
            }

            return (string)$response;
        }

        // Fallback: file_get_contents + stream context
        $opts = [
            'http' => [
                'method'      => 'GET',
                'timeout'     => 15,
                'header'      => $headers,
                'ignore_errors' => true,
            ],
        ];
        $context  = stream_context_create($opts);
        $response = @file_get_contents($url, false, $context);

        return $response === false ? null : (string)$response;
    }
}