<?php
/**
 * Utilities.php - General utility functions
 * Converted from utilities.scm (ebbot utilities module)
 */

namespace Ebbot;

class Utilities
{
    /** Characters used for nonce generation (no O, l, 0) */
    private static string $nonceChars = "ABCDEFGHIJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz123456789";

    /**
     * Generate a random nonce string of length $n.
     */
    public static function getNonce(int $n): string
    {
        $chars = self::$nonceChars;
        $len = strlen($chars);
        $nonce = '';
        for ($i = 0; $i < $n; $i++) {
            $nonce .= $chars[random_int(0, $len - 1)];
        }
        return $nonce;
    }

    /**
     * Generate a random temp filename with prefix and suffix.
     */
    public static function getRandFileName(string $pre, string $suff): string
    {
        return $pre . '-' . random_int(0, PHP_INT_MAX) . '.' . $suff;
    }

    /**
     * Read the last-posted counter from last-posted.json in $dir.
     */
    public static function getCounter(string $dir): int
    {
        $file = $dir . '/last-posted.json';
        $data = json_decode(file_get_contents($file), true);
        return (int)$data['last-posted-id'];
    }

    /**
     * Write the counter to last-posted.json in $dir.
     */
    public static function setCounter(int $x, string $dir): void
    {
        $file = $dir . '/last-posted.json';
        file_put_contents($file, json_encode(['last-posted-id' => $x]));
    }

    /**
     * Get the file extension from a filename.
     */
    public static function getFileExtension(string $f): string
    {
        return pathinfo($f, PATHINFO_EXTENSION);
    }

    /**
     * Find an entity by its 'id' field in a list of associative arrays.
     */
    public static function findById(array $lst, int $id): ?array
    {
        foreach ($lst as $item) {
            if ((int)$item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Load all excerpts from db.json in $dir as an array of assoc arrays.
     */
    public static function getAllExcerptsAlist(string $dir): array
    {
        $file = $dir . '/db.json';
        return json_decode(file_get_contents($file), true);
    }

    /**
     * Load hashtags from hashtags.json and return as a space-joined string with # prefixes.
     */
    public static function getAllHashtagsString(string $dir): string
    {
        $file = $dir . '/hashtags.json';
        $data = json_decode(file_get_contents($file), true);
        $tags = array_map(fn($t) => '#' . $t, $data['hashtags']);
        return implode(' ', $tags);
    }

    /**
     * Split a long text into tweet-sized chunks, numbered e.g. "1/3 ..."
     *
     * @param string $text  Full text
     * @param int    $size  Max chars per tweet (e.g. 280)
     * @return string[]
     */
    public static function chunkATweet(string $text, int $size): array
    {
        $sizeMod = $size - 4; // reserve space for "n/N "
        $nchars = mb_strlen($text);
        $ntweets = (int)ceil($nchars / $sizeMod);

        if ($ntweets === 1) {
            return [$text];
        }

        $chunks = [];
        $remaining = $text;
        for ($i = 1; $i <= $ntweets; $i++) {
            if ($i === $ntweets) {
                $prefix = ($ntweets > 1) ? "@ebbot {$i}/{$ntweets} " : '';
                $chunks[] = $prefix . $remaining;
            } else {
                $slice = mb_substr($remaining, 0, $sizeMod);
                $lastSpace = mb_strrpos($slice, ' ');
                if ($lastSpace === false) {
                    $lastSpace = $sizeMod;
                }
                $word = mb_substr($slice, 0, $lastSpace);
                $prefix = ($i === 1) ? "{$i}/{$ntweets} " : "@ebbot {$i}/{$ntweets} ";
                $chunks[] = $prefix . $word;
                $remaining = mb_substr($remaining, $lastSpace + 1);
            }
        }
        return $chunks;
    }

    /**
     * Resolve an image file path from a directive and base dir.
     * directive: "none" | "random" | specific filename
     */
    public static function getImageFileName(string $directive, string $dir): ?string
    {
        if ($directive === 'none') {
            return null;
        }
        if ($directive === 'random') {
            $randomDir = $dir . '/random/';
            $files = array_values(array_diff(scandir($randomDir), ['.', '..']));
            if (empty($files)) return null;
            return $randomDir . $files[array_rand($files)];
        }
        return $dir . '/specific/' . $directive;
    }

    /**
     * Return the Unix timestamp when a token expires.
     */
    public static function getExpired(int $expiresIn): int
    {
        return time() + $expiresIn;
    }

    /**
     * Encrypt an associative array to a GPG-encrypted file.
     */
    public static function encryptAlist(array $alist, string $fname, string $gpgKey): void
    {
        $json = json_encode($alist);
        $tmpFile = self::getRandFileName('f', 'txt');
        file_put_contents($tmpFile, $json);
        $command = "gpg --output " . escapeshellarg($fname)
            . " --encrypt --recipient " . escapeshellarg($gpgKey)
            . " " . escapeshellarg($tmpFile);
        shell_exec($command);
        unlink($tmpFile);
    }

    /**
     * Decrypt a GPG-encrypted JSON file and return as associative array.
     */
    public static function decryptAlist(string $fname): array
    {
        $tmpFile = self::getRandFileName('f', 'txt');
        $command = "gpg --output " . escapeshellarg($tmpFile) . " --decrypt " . escapeshellarg($fname);
        shell_exec($command);
        $json = file_get_contents($tmpFile);
        unlink($tmpFile);
        return json_decode($json, true);
    }

    /**
     * Convert a list of [key, value] pairs to a query string.
     * Start with $sep = "?" for the first call.
     */
    public static function lstToQueryString(array $lst, string $sep = '?'): string
    {
        $parts = [];
        foreach ($lst as [$key, $val]) {
            $parts[] = $key . '=' . $val;
        }
        return $sep . implode('&', $parts);
    }

    /**
     * Run a shell command and return its stdout as a string.
     */
    public static function callCommandWithOutputToString(string $cmd): string
    {
        return (string)shell_exec($cmd);
    }

    /**
     * Report on the contents of an encrypted envs file (for debugging).
     */
    public static function envsReport(string $fileName): void
    {
        $vals = self::decryptAlist($fileName);
        print_r($vals);
        $expired = $vals['expired'] ?? null;
        if ($expired !== null) {
            $remaining = $expired - time();
            echo "remaining: {$remaining}  [negative indicates expired]\n";
        }
    }
}
