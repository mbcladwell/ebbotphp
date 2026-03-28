<?php
/**
 * Twitter.php - Twitter OAuth2 posting + OAuth1 token management
 * Converted from twitter.scm (ebbot twitter module)
 */

namespace Ebbot;

class Twitter
{
    private string $consumerKey    = '';
    private string $consumerSecret = '';
    private string $bearerToken    = '';
    private string $accessToken    = '';
    private string $tokenSecret    = '';
    private string $clientId       = '';
    private string $clientSecret   = '';
    private string $redirectUri    = '';
    private string $platform       = '';
    private string $dataDir        = '';
    private int    $tweetLength    = 280;
    private string $gpgKey         = 'babweb@build-a-bot.biz';

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    public function setEnvs(array $varlst): void
    {
        $this->consumerKey    = $varlst['oauth-consumer-key']    ?? '';
        $this->consumerSecret = $varlst['oauth-consumer-secret'] ?? '';
        $this->bearerToken    = $varlst['bearer-token']          ?? '';
        $this->accessToken    = $varlst['oauth-access-token']    ?? '';
        $this->tokenSecret    = $varlst['oauth-token-secret']    ?? '';
        $this->clientId       = $varlst['client-id']             ?? '';
        $this->clientSecret   = $varlst['client-secret']         ?? '';
        $this->redirectUri    = $varlst['redirecturi']           ?? '';
        $this->platform       = $varlst['platform']              ?? '';
        $this->tweetLength    = isset($varlst['tweet-length'])
            ? (int)$varlst['tweet-length']
            : 280;
    }

    // -------------------------------------------------------------------------
    // OAuth1 request token
    // -------------------------------------------------------------------------

    /**
     * Get an OAuth1 request token.
     * Returns ['oauth_token' => ..., 'oauth_token_secret' => ...]
     */
    public function getRequestToken(string $key, string $secret, string $callbackUrl = 'http://build-a-bot.biz/twittreg2'): array
    {
        $url    = 'https://api.twitter.com/oauth/request_token';
        $params = ['oauth_callback' => $callbackUrl];

        $oauthParams = [
            'oauth_consumer_key'     => $key,
            'oauth_nonce'            => Utilities::getNonce(42),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp'        => (string)time(),
            'oauth_version'          => '1.0',
            'oauth_callback'         => $callbackUrl,
        ];
        ksort($oauthParams);
        $paramStr   = http_build_query($oauthParams, '', '&', PHP_QUERY_RFC3986);
        $baseStr    = 'POST&' . rawurlencode($url) . '&' . rawurlencode($paramStr);
        $signingKey = rawurlencode($secret) . '&';
        $signature  = base64_encode(hash_hmac('sha1', $baseStr, $signingKey, true));
        $oauthParams['oauth_signature'] = $signature;
        ksort($oauthParams);

        $headerParts = [];
        foreach ($oauthParams as $k => $v) {
            $headerParts[] = rawurlencode($k) . '="' . rawurlencode($v) . '"';
        }
        $authHeader = 'OAuth ' . implode(', ', $headerParts);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $authHeader],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        parse_str($resp, $result);
        return $result;
    }

    // -------------------------------------------------------------------------
    // OAuth2 PKCE — get / refresh access token
    // -------------------------------------------------------------------------

    /**
     * Exchange an authorization code for an access token (first time).
     * Saves the result encrypted to $dataDir/oauth1_access_token_envs.
     */
    public function initGetAccessToken(string $authCode, string $clid, string $ruri, string $dataDir): void
    {
        $url = 'https://api.twitter.com/2/oauth2/token';
        $qry = Utilities::lstToQueryString([
            ['grant_type',       'authorization_code'],
            ['client_id',        $clid],
            ['code',             $authCode],
            ['code_verifier',    'abcdefgh'],
            ['redirect_uri',     $ruri],
            ['token_type_hint',  'access_token'],
        ], '?');

        $ch = curl_init($url . $qry);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);

        $alst    = json_decode($body, true);
        $expired = Utilities::getExpired((int)($alst['expires_in'] ?? 0));
        $alst['expired'] = $expired;

        $outFile = $dataDir . '/oauth1_access_token_envs';
        if (file_exists($outFile)) {
            unlink($outFile);
        }
        Utilities::encryptAlist($alst, $outFile, $this->gpgKey);
    }

    /**
     * Refresh an expired access token and save back to disk.
     * Returns the new access_token string.
     */
    public function refreshAccessToken(string $refreshToken, string $dataDir): string
    {
        $url = 'https://api.twitter.com/2/oauth2/token';
        $qry = Utilities::lstToQueryString([
            ['refresh_token', $refreshToken],
            ['client_id',     $this->clientId],
            ['grant_type',    'refresh_token'],
        ], '?');

        $ch = curl_init($url . $qry);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: x-www-form-urlencoded'],
        ]);
        $body = curl_exec($ch);
        curl_close($ch);

        $alst    = json_decode($body, true);
        $expired = Utilities::getExpired((int)($alst['expires_in'] ?? 0));
        $alst['expired'] = $expired;

        $outFile = $dataDir . '/oauth1_access_token_envs';
        if (file_exists($outFile)) {
            unlink($outFile);
        }
        Utilities::encryptAlist($alst, $outFile, $this->gpgKey);
        return $alst['access_token'] ?? '';
    }

    /**
     * Return a valid access token, refreshing if expired.
     */
    public function repeatGetAccessToken(string $dataDir): string
    {
        $envs         = Utilities::decryptAlist($dataDir . '/oauth1_access_token_envs');
        $refreshToken = $envs['refresh_token'] ?? '';
        $isExpired    = ($envs['expired'] ?? 0) < time();

        if ($isExpired) {
            return $this->refreshAccessToken($refreshToken, $dataDir);
        }
        return $envs['access_token'] ?? '';
    }

    // -------------------------------------------------------------------------
    // Get media id via twurl
    // -------------------------------------------------------------------------

    public function twurlGetMediaId(string $picFileName): string
    {
        $command = "twurl -X POST -H upload.twitter.com /1.1/media/upload.json?media_category=TWEET_IMAGE -f "
            . escapeshellarg($picFileName) . " -F media";
        $js  = Utilities::callCommandWithOutputToString($command);
        $lst = json_decode($js, true);
        return $lst['media_id_string'] ?? '';
    }

    // -------------------------------------------------------------------------
    // OAuth2 post tweet
    // -------------------------------------------------------------------------

    /**
     * Post a tweet via OAuth2 Bearer token.
     *
     * @param string      $text     Tweet text
     * @param string|null $mediaId  Media id (or null)
     * @param string|null $replyId  Tweet id to reply to (or null)
     * @param string      $dataDir  Data directory (for token refresh)
     * @return array  Raw response body decoded
     */
    public function oauth2PostTweet(string $text, ?string $mediaId, ?string $replyId, string $dataDir): array
    {
        $uri         = 'https://api.twitter.com/2/tweets';
        $accessToken = $this->repeatGetAccessToken($dataDir);
        $bearer      = 'Bearer ' . $accessToken;

        $payload = ['text' => $text];
        if ($mediaId) {
            $payload['media'] = ['media_ids' => [$mediaId]];
        }
        if ($replyId) {
            $payload['reply'] = ['in_reply_to_tweet_id' => $replyId];
        }

        $ch = curl_init($uri);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $bearer,
                'Content-Type: application/json',
            ],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        return json_decode($resp, true);
    }

    /**
     * Post a thread of tweets recursively via OAuth2.
     *
     * @param string[]    $lst      Array of tweet texts
     * @param string|null $mediaId  Media id for first tweet
     * @param string|null $replyId  Initial reply id (null for new thread)
     * @param string      $dataDir  Data directory
     * @param string      $hashtags Hashtag string appended to last tweet
     * @param int         $counter  Internal counter (start at 0)
     */
    public function oauth2PostTweetRecurse(
        array $lst,
        ?string $mediaId,
        ?string $replyId,
        string $dataDir,
        string $hashtags,
        int $counter
    ): void {
        if (count($lst) === 1) {
            $this->oauth2PostTweet($lst[0] . ' ' . $hashtags, null, $replyId, $dataDir);
            return;
        }

        if ($counter === 0) {
            $resp       = $this->oauth2PostTweet($lst[0], $mediaId, $replyId, $dataDir);
            $newReplyId = $resp['data']['id'] ?? null;
            $this->oauth2PostTweetRecurse(array_slice($lst, 1), $mediaId, $newReplyId, $dataDir, $hashtags, $counter + 1);
        } else {
            $resp       = $this->oauth2PostTweet($lst[0], null, $replyId, $dataDir);
            $newReplyId = $resp['data']['id'] ?? null;
            $this->oauth2PostTweetRecurse(array_slice($lst, 1), null, $newReplyId, $dataDir, $hashtags, $counter + 1);
        }
    }

    // -------------------------------------------------------------------------
    // Main runner — mirrors (main args) in twitter.scm
    // -------------------------------------------------------------------------

    /**
     * @param string $dataDir  Path to the bot data directory
     */
    public function run(string $dataDir): void
    {
        $this->dataDir = $dataDir;
        $envs = Env::getEnvs($dataDir);
        $this->setEnvs($envs);

        $counter     = Utilities::getCounter($dataDir);
        $allExcerpts = Utilities::getAllExcerptsAlist($dataDir);
        $maxId       = (int)$allExcerpts[0]['id'];
        $newCounter  = ($counter === $maxId) ? 0 : $counter + 1;
        $entity      = Utilities::findById($allExcerpts, $newCounter);
        $tweets      = Utilities::chunkATweet($entity['content'], $this->tweetLength);
        $hashtags    = Utilities::getAllHashtagsString($dataDir);
        $directive   = $entity['image'];
        $imageFile   = Utilities::getImageFileName($directive, $dataDir);
        $mediaId     = $imageFile ? $this->twurlGetMediaId($imageFile) : null;

        Utilities::setCounter($newCounter, $dataDir);
        $this->oauth2PostTweetRecurse($tweets, $mediaId, null, $dataDir, $hashtags, 0);
    }
}

// CLI entry point
if (PHP_SAPI === 'cli' && isset($argv[1])) {
    require_once __DIR__ . '/Env.php';
    require_once __DIR__ . '/Utilities.php';
    $tw = new \Ebbot\Twitter();
    $tw->run($argv[1]);
}
