<?php
/**
 * TwitterOauth1.php - Twitter OAuth1 flow (request token, access token, post tweet)
 * Converted from twitter-oauth1.scm (ebbot twitter-oauth1 module)
 */

namespace Ebbot;

class TwitterOauth1
{
    private string $consumerKey    = '';
    private string $consumerSecret = '';
    private string $accessToken    = '';
    private string $tokenSecret    = '';

    public function __construct(array $envs = [])
    {
        if ($envs) {
            $this->consumerKey    = $envs['oauth-consumer-key']    ?? '';
            $this->consumerSecret = $envs['oauth-consumer-secret'] ?? '';
            $this->accessToken    = $envs['oauth-access-token']    ?? '';
            $this->tokenSecret    = $envs['oauth-token-secret']    ?? '';
        }
    }

    // -------------------------------------------------------------------------
    // OAuth1 signing helpers
    // -------------------------------------------------------------------------

    private function buildOauth1Header(string $url, string $method, array $extraParams = []): string
    {
        $oauthParams = [
            'oauth_consumer_key'     => $this->consumerKey,
            'oauth_nonce'            => Utilities::getNonce(42),
            'oauth_signature_method' => 'HMAC-SHA1',
            'oauth_timestamp'        => (string)time(),
            'oauth_token'            => $this->accessToken,
            'oauth_version'          => '1.0',
        ];

        $allParams = array_merge($oauthParams, $extraParams);
        ksort($allParams);

        $paramStr   = http_build_query($allParams, '', '&', PHP_QUERY_RFC3986);
        $baseStr    = strtoupper($method) . '&' . rawurlencode($url) . '&' . rawurlencode($paramStr);
        $signingKey = rawurlencode($this->consumerSecret) . '&' . rawurlencode($this->tokenSecret);
        $signature  = base64_encode(hash_hmac('sha1', $baseStr, $signingKey, true));

        $oauthParams['oauth_signature'] = $signature;
        ksort($oauthParams);

        $parts = [];
        foreach ($oauthParams as $k => $v) {
            $parts[] = rawurlencode($k) . '="' . rawurlencode($v) . '"';
        }
        return 'OAuth ' . implode(', ', $parts);
    }

    // -------------------------------------------------------------------------
    // Request token (step 1 of OAuth1 dance)
    // -------------------------------------------------------------------------

    /**
     * Get a request token from Twitter.
     * Returns ['oauth_token' => ..., 'oauth_token_secret' => ...]
     */
    public function getRequestToken(string $key, string $secret, string $callbackUrl = 'https://build-a-bot.biz/bab/register2.php'): array
    {
        $this->consumerKey    = $key;
        $this->consumerSecret = $secret;
        $this->accessToken    = '';
        $this->tokenSecret    = '';

        $url    = 'https://api.twitter.com/oauth/request_token';
        $params = ['oauth_callback' => $callbackUrl];
        $auth   = $this->buildOauth1Header($url, 'POST', $params);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $auth],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        parse_str($resp, $result);
        return $result;
    }

    // -------------------------------------------------------------------------
    // Access token (step 3 of OAuth1 dance)
    // -------------------------------------------------------------------------

    /**
     * Exchange a request token + verifier for an access token.
     */
    public function getAccessToken(string $oauthToken, string $oauthVerifier): array
    {
        $url    = 'https://api.twitter.com/oauth/access_token';
        $params = [
            'oauth_token'    => $oauthToken,
            'oauth_verifier' => $oauthVerifier,
        ];
        $auth = $this->buildOauth1Header($url, 'POST', $params);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $auth],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        parse_str($resp, $result);
        return $result;
    }

    // -------------------------------------------------------------------------
    // Verify credentials / get user data
    // -------------------------------------------------------------------------

    /**
     * Verify credentials and return user data.
     */
    public function getUserData(string $token, string $tokenSecret): array
    {
        $savedToken  = $this->accessToken;
        $savedSecret = $this->tokenSecret;
        $this->accessToken  = $token;
        $this->tokenSecret  = $tokenSecret;

        $url  = 'https://api.twitter.com/1.1/account/verify_credentials.json';
        $auth = $this->buildOauth1Header($url, 'GET');

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Authorization: ' . $auth],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        $this->accessToken  = $savedToken;
        $this->tokenSecret  = $savedSecret;

        return json_decode($resp, true);
    }

    // -------------------------------------------------------------------------
    // Post tweet (OAuth1 v1.1 statuses/update)
    // -------------------------------------------------------------------------

    /**
     * Post a tweet via OAuth1.
     */
    public function postTweet(string $text, string $replyId = '', string $mediaId = ''): array
    {
        $url    = 'https://api.twitter.com/2/tweets';
        $params = ['status' => $text];
        if ($replyId !== '') {
            $params['in_reply_to_status_id'] = $replyId;
        }
        if ($mediaId !== '') {
            $params['media_ids'] = $mediaId;
        }

        $auth = $this->buildOauth1Header($url, 'POST', $params);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: ' . $auth,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        return json_decode($resp, true);
    }

    /**
     * Post a thread of tweets recursively.
     *
     * @param string[] $lst      Array of tweet texts
     * @param string   $replyId  Reply-to id ('' for new thread)
     * @param string   $mediaId  Media id for first tweet ('' for none)
     * @param int      $counter  Internal counter (start at 0)
     */
    public function postTweetRecurse(array $lst, string $replyId, string $mediaId, int $counter): void
    {
        if (count($lst) === 1) {
            $this->postTweet($lst[0], $replyId, '');
            return;
        }

        if ($counter === 0) {
            $resp       = $this->postTweet($lst[0], $replyId, $mediaId);
            $newReplyId = $resp['id_str'] ?? '';
            $this->postTweetRecurse(array_slice($lst, 1), $newReplyId, $mediaId, $counter + 1);
        } else {
            $resp       = $this->postTweet($lst[0], $replyId, '');
            $newReplyId = $resp['id_str'] ?? '';
            $this->postTweetRecurse(array_slice($lst, 1), $newReplyId, '', $counter + 1);
        }
    }

    // -------------------------------------------------------------------------
    // CLI main — mirrors (main args) in twitter-oauth1.scm
    // -------------------------------------------------------------------------

    /**
     * Interactive OAuth1 PIN flow.
     *
     * @param string $oauthToken    Request token (from argv[1])
     * @param string $oauthVerifier Verifier / PIN (from argv[2])
     */
    public function main(string $oauthToken, string $oauthVerifier): void
    {
        $requestData = $this->getRequestToken($this->consumerKey, $this->consumerSecret);
        $token       = $requestData['oauth_token'] ?? '';
        $uri         = 'https://api.twitter.com/oauth/authenticate?oauth_token=' . $token;
        echo $uri . "\n";

        $accessData = $this->getAccessToken($oauthToken, $oauthVerifier);
        print_r($accessData);
    }
}

// CLI entry point
if (PHP_SAPI === 'cli' && isset($argv[1], $argv[2])) {
    require_once __DIR__ . '/Env.php';
    require_once __DIR__ . '/Utilities.php';
    $t = new \Ebbot\TwitterOauth1();
    $t->main($argv[1], $argv[2]);
}
