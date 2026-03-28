<?php
/**
 * Format.php - Quote/excerpt formatter
 * Converted from format.scm (ebbot format module)
 *
 * Input:  a text file with quotes delimited by newlines (pairs: content, image)
 * Output: db.json suitable for use as the quote database
 */

namespace Ebbot;

class Format
{
    private string $workingDir = '';
    private string $db = '/db.json';

    public function __construct(string $workingDir = '')
    {
        $this->workingDir = $workingDir;
    }

    /**
     * Read all lines from a file and return as array.
     */
    public function getAllNewQuotes(string $file): array
    {
        $content = file_get_contents($file);
        return explode("\n", $content);
    }

    /**
     * Replace special/offensive characters with URL-safe equivalents.
     */
    public function cleanChars(string $s): string
    {
        $replacements = [
            "'"  => '%27',
            "\u{2019}" => '%27',  // right single quotation mark
            '"'  => '%22',
            "\u{201C}" => '%22',  // left double quotation mark
            "\u{201D}" => '%22',  // right double quotation mark
            "\u{2026}" => '...',  // ellipsis
            ';'  => '%3B',
            "\u{2014}" => '-',    // em dash
        ];
        return str_replace(array_keys($replacements), array_values($replacements), $s);
    }

    /**
     * Process flat list of alternating [content, image, content, image, ...]
     * into structured records with id, content, image fields.
     *
     * @param string[] $lines  Flat array of lines (pairs: content line, image line)
     * @param int      $start  Starting id counter
     * @return array[]
     */
    public function processQuotes(array $lines, int $start = 0): array
    {
        $result = [];
        $counter = $start;
        $count = count($lines);

        for ($i = 0; $i + 1 < $count; $i += 2) {
            $content = $lines[$i];
            $image   = $lines[$i + 1] ?? '';
            if (strlen($content) > 2) {
                $result[] = [
                    'content' => $this->cleanChars($content),
                    'image'   => $image,
                    'id'      => $counter,
                ];
                $counter++;
            }
        }

        // Handle odd last element
        if ($count % 2 !== 0) {
            $content = $lines[$count - 1];
            if (strlen($content) > 2) {
                $result[] = [
                    'content' => $this->cleanChars($content),
                    'image'   => '',
                    'id'      => $counter,
                ];
            }
        }

        return $result;
    }

    /**
     * Write the processed quotes array to db.json.
     */
    public function saveQuotesAsJson(array $quotes): void
    {
        $file = $this->workingDir . '/db.json';
        file_put_contents($file, json_encode(array_values($quotes)));
    }

    /**
     * Main entry point.
     *
     * @param string $workingDir       Working directory
     * @param string $newExcerptsFile  Filename (relative to workingDir) of new excerpts
     */
    public function run(string $workingDir, string $newExcerptsFile): void
    {
        $startTime = microtime(true);
        $this->workingDir = $workingDir;

        $allNewQuotes = $this->getAllNewQuotes($workingDir . '/' . $newExcerptsFile);
        $newList = $this->processQuotes($allNewQuotes, 0);
        $this->saveQuotesAsJson($newList);

        $elapsed = ceil((microtime(true) - $startTime) / 60);
        print_r($allNewQuotes);
    }
}

// CLI entry point
if (PHP_SAPI === 'cli' && isset($argv[1], $argv[2])) {
    $fmt = new \Ebbot\Format();
    $fmt->run($argv[1], $argv[2]);
}
