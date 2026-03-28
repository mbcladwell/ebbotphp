<?php
/**
 * Mastodon.php - Post toots and images to Mastodon
 * Converted from mastodon.scm (ebbot mastodon module)
 */

namespace Ebbot;

class Mastodon
{
    private string $bearerToken   = '';
    private string $clientId      = '';
    private string $clientSecret  = '';
    private string $redirectUri   = '';
    private string $platform      = '';
    private string $dataDir       = '';
    private int    $tweetLength   = 500;

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    public function setEnvs(array $varlst): void
    {
        $this->bearerToken  = $varlst['bearer-token']        ?? '';
        $this->clientId     = $varlst['client-id']           ?? '';
        $this->clientSecret = $varlst['client-secret']       ?? '';
        $this->redirectUri  = $varlst['redirecturi']         ?? '';
        $this->platform     = $varlst['platform']            ?? '';
        $this->tweetLength  = isset($varlst['tweet-length'])
            ? (int)$varlst['tweet-length']
            : 500;
    }

    // -------------------------------------------------------------------------
    // Media upload
    // -------------------------------------------------------------------------

    /**
     * Upload an image to Mastodon and return the media attachment id.
     */
    public function postImage(string $imagePath): ?string
    {
        $uri          = 'https://mastodon.social/api/v2/media';
        $imageData    = file_get_contents($imagePath);
        $baseName     = basename($imagePath);
        $fileExt      = Utilities::getFileExtension($imagePath);
        $boundary     = '----PHPMastodonBoundary' . Utilities::getNonce(8);

        // Build multipart body
        $body  = "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"file\"; filename={$baseName}\r\n";
        $body .= "Content-Type: image/{$fileExt}\r\n\r\n";
        $body .= $imageData;
        $body .= "\r\n--{$boundary}--\r\n";

        $ch = curl_init($uri);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->bearerToken,
                'Content-Type: multipart/form-data; boundary=' . $boundary,
            ],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        $lst = json_decode($resp, true);
        return $lst['id'] ?? null;
    }

    // -------------------------------------------------------------------------
    // Posting toots
    // -------------------------------------------------------------------------

    /**
     * Post a single toot.
     *
     * @param string      $text     Toot content
     * @param string|null $mediaId  Mastodon media attachment id (or null)
     * @param string|null $replyId  Status id to reply to (or null)
     * @return string|null  The new status id
     */
    public function postToot(string $text, ?string $mediaId, ?string $replyId): ?string
    {
        $uri     = 'https://mastodon.social/api/v1/statuses';
        $payload = 'status=' . rawurlencode($text);
        if ($mediaId) {
            $payload .= '&media_ids[]=' . rawurlencode($mediaId);
        }
        if ($replyId) {
            $payload .= '&in_reply_to_id=' . rawurlencode($replyId);
        }

        $ch = curl_init($uri);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->bearerToken,
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);

        $lst = json_decode($resp, true);
        return $lst['id'] ?? null;
    }

    /**
     * Post a thread of toots (chunked tweet list).
     *
     * @param string[]    $lst       Array of toot texts
     * @param string|null $replyId   Initial reply id (null for new thread)
     * @param string|null $mediaId   Media id for the first toot
     * @param int         $counter   Internal counter (start at 0)
     * @param string      $hashtags  Hashtag string appended to last toot
     */
    public function postTootRecurse(
        array $lst,
        ?string $replyId,
        ?string $mediaId,
        int $counter,
        string $hashtags
    ): void {
        if (count($lst) === 1) {
            // Last (or only) toot — append hashtags
            $this->postToot($lst[0] . ' ' . $hashtags, $mediaId, $replyId);
            return;
        }

        if ($counter === 0) {
            $newReplyId = $this->postToot($lst[0], $mediaId, $replyId);
            $this->postTootRecurse(array_slice($lst, 1), $newReplyId, null, $counter + 1, $hashtags);
        } else {
            $newReplyId = $this->postToot($lst[0], null, $replyId);
            $this->postTootRecurse(array_slice($lst, 1), $newReplyId, null, $counter + 1, $hashtags);
        }
    }

    // -------------------------------------------------------------------------
    // Main runner
    // -------------------------------------------------------------------------

    /**
     * Main entry point — mirrors (main args) in mastodon.scm.
     *
     * @param string $dataDir  Path to the bot data directory
     */
    public function mastodonRunner(string $dataDir): void
    {
        $this->dataDir = $dataDir;
        $envs = Env::getEnvs($dataDir);
        $this->setEnvs($envs);

        $counter     = Utilities::getCounter($dataDir);
        $allExcerpts = Utilities::getAllExcerptsAlist($dataDir);
        $maxId       = (int)$allExcerpts[0]['id'];
        $newCounter  = ($counter === $maxId) ? 0 : $counter + 1;
        $entity      = Utilities::findById($allExcerpts, $newCounter);
        $toots       = Utilities::chunkATweet($entity['content'], $this->tweetLength);
        $hashtags    = Utilities::getAllHashtagsString($dataDir);
        $directive   = $entity['image'];
        $imageFile   = Utilities::getImageFileName($directive, $dataDir);
        $mediaId     = null;

        if ($imageFile) {
            $mediaId = $this->postImage($imageFile);
        }

        Utilities::setCounter($newCounter, $dataDir);
        $this->postTootRecurse($toots, null, $mediaId, 0, $hashtags);
    }
}

// CLI entry point
if (PHP_SAPI === 'cli' && isset($argv[1])) {
    require_once __DIR__ . '/Env.php';
    require_once __DIR__ . '/Utilities.php';
    $mast = new \Ebbot\Mastodon();
    $mast->mastodonRunner($argv[1]);
}
