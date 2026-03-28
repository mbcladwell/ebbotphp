<?php
/**
 * Image.php - Twitter media upload (chunked INIT/APPEND/FINALIZE)
 * Converted from image.scm (ebbot image module)
 */

namespace Ebbot;

class Image
{
    private string $consumerKey;
    private string $consumerSecret;
    private string $accessToken;
    private string $tokenSecret;

    public function __construct(array $envs)
    {
        $this->consumerKey    = $envs['oauth-consumer-key']    ?? '';
        $this->consumerSecret = $envs['oauth-consumer-secret'] ?? '';
        $this->accessToken    = $envs['oauth-access-token']    ?? '';
        $this->tokenSecret    = $envs['oauth-token-secret']    ?? '';
    }

    // -------------------------------------------------------------------------
    // OAuth1 helpers
    // -------------------------------------------------------------------------

    private function oauth1Timestamp(): string
    {
        return (string)time();
    }

    private function oauth1Nonce(): string
    {
        return Utilities::getNonce(20);
    }

    /**
     * Build OAuth1 Authorization header for a POST request.
     *
     * @param string $url
     * @param array  $extraParams  Additional OAuth/body params to include in signature
     * @return string  Full "OAuth ..." header value
     */
    private function buildOauth1Header(string $url, array $extraParams = []): string
    {
        $oauthParams = [
            'oauth_consumer_key'     => $this->consumerKey,
            'oauth_nonce'            => $this->oauth1Nonce(),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp'        => $this->oauth1Timestamp(),
            'oauth_token'            => $this->accessToken,
            'oauth_version'          => '1.0',
        ];

        $allParams = array_merge($oauthParams, $extraParams);
        ksort($allParams);

        // Build base string
        $paramStr = http_build_query($allParams, '', '&', PHP_QUERY_RFC3986);
        $baseStr  = 'POST&' . rawurlencode($url) . '&' . rawurlencode($paramStr);

        // Signing key
        $signingKey = rawurlencode($this->consumerSecret) . '&' . rawurlencode($this->tokenSecret);
        $signature  = base64_encode(hash_hmac('sha1', $baseStr, $signingKey, true));

        $oauthParams['oauth_signature'] = $signature;
        ksort($oauthParams);

        $headerParts = [];
        foreach ($oauthParams as $k => $v) {
            $headerParts[] = rawurlencode($k) . '="' . rawurlencode($v) . '"';
        }
        return 'OAuth ' . implode(', ', $headerParts);
    }

    /**
     * POST to Twitter upload endpoint with OAuth1 header.
     */
    private function uploadRequest(array $bodyParams): array
    {
        $url = 'https://upload.twitter.com/1.1/media/upload.json';
        $authHeader = $this->buildOauth1Header($url, $bodyParams);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($bodyParams),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $authHeader,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['code' => $code, 'body' => $body];
    }

    // -------------------------------------------------------------------------
    // INIT / APPEND / FINALIZE
    // -------------------------------------------------------------------------

    /**
     * INIT: tell Twitter about the upload, get back a media_id.
     */
    public function uploadMediaInit(string $fileName): array
    {
        $sizeBytes = (string)filesize($fileName);
        $ext       = Utilities::getFileExtension($fileName);
        $mediaType = 'image/' . $ext;

        $params = [
            'command'        => 'INIT',
            'total_bytes'    => $sizeBytes,
            'media_type'     => $mediaType,
            'media_category' => 'TWEET_IMAGE',
        ];

        $resp = $this->uploadRequest($params);
        return json_decode($resp['body'], true);
    }

    /**
     * APPEND: send one base64 chunk.
     */
    public function uploadMediaAppend(string $mediaId, string $mediaChunk, int $segmentIndex): void
    {
        $params = [
            'command'       => 'APPEND',
            'media_id'      => $mediaId,
            'media'         => $mediaChunk,
            'segment_index' => (string)$segmentIndex,
        ];
        $this->uploadRequest($params);
    }

    /**
     * FINALIZE: tell Twitter the upload is complete.
     */
    public function uploadMediaFinalize(string $mediaId): array
    {
        $params = [
            'command'  => 'FINALIZE',
            'media_id' => $mediaId,
        ];
        $resp = $this->uploadRequest($params);
        return json_decode($resp['body'], true);
    }

    // -------------------------------------------------------------------------
    // Chunking helpers
    // -------------------------------------------------------------------------

    /**
     * Split a base64-encoded image string into chunks of $chunkSize characters.
     */
    public function getImageChunks(string $bytes64, int $chunkSize): array
    {
        return str_split($bytes64, $chunkSize);
    }

    /**
     * Read an image file, base64-encode it, and split into chunks.
     */
    public function chunkAnImage(string $imageFileName, int $chunkSize): array
    {
        $bytes64 = base64_encode(file_get_contents($imageFileName));
        return $this->getImageChunks($bytes64, $chunkSize);
    }

    // -------------------------------------------------------------------------
    // High-level upload
    // -------------------------------------------------------------------------

    /**
     * Full upload: INIT → APPEND (all chunks) → FINALIZE.
     * Returns ['media-id' => ..., 'file-name' => ..., 'expires' => ...]
     *
     * @param string $imgFile    Path to image file
     * @param int    $chunkSize  Base64 chars per chunk (e.g. 2000)
     */
    public function uploadImage(string $imgFile, int $chunkSize = 2000): array
    {
        $allChunks = $this->chunkAnImage($imgFile, $chunkSize);
        $initData  = $this->uploadMediaInit($imgFile);
        $mediaId   = $initData['media_id_string'] ?? (string)($initData['media_id'] ?? '');

        foreach ($allChunks as $i => $chunk) {
            $this->uploadMediaAppend($mediaId, $chunk, $i);
        }

        $finalData          = $this->uploadMediaFinalize($mediaId);
        $returnedMediaId    = $finalData['media_id_string'] ?? $mediaId;
        $expiresAfterSecs   = (int)($finalData['expires_after_secs'] ?? 0);
        $expires            = time() + $expiresAfterSecs;

        return [
            'media-id'  => $returnedMediaId,
            'file-name' => $imgFile,
            'expires'   => $expires,
        ];
    }
}
