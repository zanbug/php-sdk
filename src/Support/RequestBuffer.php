<?php

namespace Zanbug\Sdk\Support;

/**
 * Local buffer for per-request logs (opt-in: ZANBUG_REQUESTS_BUFFER=true).
 *
 * Without it every web request opens its own HTTPS connection to Zanbug, which
 * costs the host application a TLS handshake (tens of ms of CPU) per hit. Here a
 * row is appended to a local file; once the file holds $maxRows rows or its first
 * row is $maxSeconds old, it is renamed to a batch and sent in ONE POST.
 *
 *   buffer.log          rows still being collected ("<unix time>\t<json>\n")
 *   batch-<time>-*.log  closed batches; deleted once Zanbug has accepted them
 *
 * A batch survives an outage or a 429 and is retried when the next one closes.
 * Pending batches are bounded (age and total size), so the disk cannot fill up.
 * Every storage problem makes add() return false and the caller sends directly.
 */
class RequestBuffer
{
    const MAX_ROWS = 500;
    const MAX_ROW_BYTES = 8192;
    const MAX_PENDING_BYTES = 5242880;
    const MAX_PENDING_AGE = 3600;
    const BATCHES_PER_DRAIN = 3;

    /** @var string */
    private $dir;
    /** @var int */
    private $maxRows;
    /** @var int */
    private $maxSeconds;
    /** @var bool */
    private $due = false;
    /** @var int|null Injectable clock for tests. */
    private $now;

    /**
     * @param string      $key        Project key + host, so two projects never share a file.
     * @param int         $maxRows
     * @param int         $maxSeconds
     * @param string|null $baseDir    Defaults to the system temp dir.
     */
    public function __construct($key, $maxRows = 100, $maxSeconds = 30, $baseDir = null)
    {
        $base = ($baseDir !== null && $baseDir !== '') ? $baseDir : sys_get_temp_dir();
        // One directory per OS user: rows hold IPs and must not be shared.
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
        $this->dir = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . 'zanbug-requests-' . md5((string) $key) . '-' . $uid;
        $this->maxRows = max(1, min(self::MAX_ROWS, (int) $maxRows));
        $this->maxSeconds = max(1, (int) $maxSeconds);
    }

    public function setNow($ts)
    {
        $this->now = $ts;
    }

    public function directory()
    {
        return $this->dir;
    }

    /** @return bool true when a batch has been closed and drain() should run. */
    public function due()
    {
        return $this->due;
    }

    /**
     * @param array $row
     * @return bool false when the row could not be stored.
     */
    public function add(array $row)
    {
        $json = json_encode($row, Compat::jsonFlags());
        if ($json === false || strlen($json) > self::MAX_ROW_BYTES || !$this->prepareDir()) {
            return false;
        }

        $lock = @fopen($this->path('.lock'), 'c');
        if (!$lock) {
            return false;
        }
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            return false;
        }

        $file = $this->path('buffer.log');
        $stored = @file_put_contents($file, $this->now() . "\t" . $json . "\n", FILE_APPEND) !== false;
        if ($stored) {
            $this->closeIfDue($file);
        }

        flock($lock, LOCK_UN);
        fclose($lock);

        return $stored;
    }

    /**
     * Send closed batches, oldest first. $send receives a list of rows and
     * returns the HTTP status code (0 when nothing was delivered).
     *
     * @param callable $send
     */
    public function drain($send)
    {
        $this->due = false;
        $sent = 0;
        foreach ($this->batches() as $file) {
            if ($sent >= self::BATCHES_PER_DRAIN) {
                break;
            }
            $handle = @fopen($file, 'r+');
            if (!$handle) {
                continue;
            }
            // Another worker is sending this one.
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }

            $rows = $this->parse((string) stream_get_contents($handle));
            $done = true;
            if (!empty($rows)) {
                $done = $this->isFinal((int) call_user_func($send, $rows));
                $sent++;
            }
            if ($done) {
                // Emptied while still locked: nobody can send it a second time.
                ftruncate($handle, 0);
            }
            flock($handle, LOCK_UN);
            fclose($handle);

            if (!$done) {
                break; // Zanbug is not accepting now — retry with the next batch.
            }
            @unlink($file);
        }
    }

    /** Accepted, or rejected for good (bad key, bad payload). 429/5xx are retried. */
    private function isFinal($status)
    {
        if ($status >= 200 && $status < 300) {
            return true;
        }

        return $status >= 400 && $status < 500 && $status !== 408 && $status !== 429;
    }

    private function closeIfDue($file)
    {
        $content = (string) @file_get_contents($file);
        $tab = strpos($content, "\t");
        $first = $tab === false ? 0 : (int) substr($content, 0, $tab);
        if (substr_count($content, "\n") < $this->maxRows && $this->now() - $first < $this->maxSeconds) {
            return;
        }
        if (@rename($file, $this->path('batch-' . $this->now() . '-' . uniqid('', true) . '.log'))) {
            $this->due = true;
            $this->prune();
        }
    }

    /** Drop batches that are too old, then the oldest ones above the size limit. */
    private function prune()
    {
        $sizes = array();
        foreach ($this->batches() as $file) {
            if (preg_match('/batch-(\d+)-/', basename($file), $m) && $this->now() - (int) $m[1] > self::MAX_PENDING_AGE) {
                @unlink($file);
                continue;
            }
            clearstatcache(true, $file);
            $sizes[$file] = (int) @filesize($file);
        }
        $total = array_sum($sizes);
        foreach ($sizes as $file => $size) {
            if ($total <= self::MAX_PENDING_BYTES) {
                break;
            }
            @unlink($file);
            $total -= $size;
        }
    }

    private function batches()
    {
        $files = glob($this->path('batch-*.log'));
        if (!is_array($files)) {
            return array();
        }
        sort($files);

        return $files;
    }

    private function parse($content)
    {
        $rows = array();
        foreach (explode("\n", $content) as $line) {
            $tab = strpos($line, "\t");
            if ($tab === false) {
                continue;
            }
            $row = json_decode(substr($line, $tab + 1), true);
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return array_slice($rows, 0, self::MAX_ROWS);
    }

    /** The directory must be a real one that belongs to us (the temp dir is shared). */
    private function prepareDir()
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        if (!is_dir($this->dir) || is_link($this->dir) || !is_writable($this->dir)) {
            return false;
        }

        return !function_exists('posix_geteuid') || @fileowner($this->dir) === posix_geteuid();
    }

    private function path($name)
    {
        return $this->dir . DIRECTORY_SEPARATOR . $name;
    }

    private function now()
    {
        return $this->now !== null ? $this->now : time();
    }
}
