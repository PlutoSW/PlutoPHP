<?php
namespace Pluto\Queue;

final class FileStore implements Store
{
    public function __construct(private string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create queue directory: $dir");
        }
    }

    public function update(callable $callback): mixed
    {
        $lock = @fopen($this->path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            if ($lock) fclose($lock);
            throw new \RuntimeException('Cannot lock queue file');
        }
        $temp = null;
        try {
            $raw = is_file($this->path) ? file_get_contents($this->path) : '{}';
            if ($raw === false) throw new \RuntimeException('Cannot read queue file');
            $state = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($state)) throw new \RuntimeException('Invalid queue state');
            $result = $callback($state);
            $json = json_encode($state, JSON_THROW_ON_ERROR);
            $temp = $this->path . '.' . bin2hex(random_bytes(12)) . '.new';
            $file = @fopen($temp, 'x');
            if (!$file) throw new \RuntimeException('Cannot create queue state file');
            try {
                chmod($temp, 0600);
                if (fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                    throw new \RuntimeException('Cannot write queue state');
                }
                if (function_exists('fsync') && !fsync($file)) throw new \RuntimeException('Cannot sync queue state');
            } finally {
                fclose($file);
            }
            if (!rename($temp, $this->path)) throw new \RuntimeException('Cannot replace queue state');
            $temp = null;
            return $result;
        } finally {
            if ($temp !== null && is_file($temp)) unlink($temp);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
