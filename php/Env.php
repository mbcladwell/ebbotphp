<?php
/**
 * Env.php - Environment/credentials loader
 * Converted from env.scm (ebbot env module)
 */

namespace Ebbot;

class Env
{
    public static string $gpgKey = "babweb@build-a-bot.biz";

    /**
     * Decrypt and parse the 'envs' file in the given directory.
     * Returns an associative array of env vars, or false if not readable.
     *
     * @param string $dir  Path to directory containing the 'envs' GPG-encrypted file
     * @return array|false
     */
    public static function getEnvs(string $dir): array|false
    {
        $envsFile = $dir . '/envs';
        if (!is_readable($envsFile)) {
            return false;
        }

        $command = "gpg --decrypt " . escapeshellarg($envsFile);
        $json = shell_exec($command);
        if ($json === null) {
            return false;
        }

        return json_decode($json, true);
    }
}
