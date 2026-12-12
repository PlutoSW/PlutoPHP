<?php

namespace Pluto;

class Storage
{
    private $storage = BASE_PATH . '/storage';
    private $path = '/';
    public function __construct()
    {
        if (!file_exists($this->storage)) {
            mkdir($this->storage, 0777);
        }
        $this->path = $this->storage . '/';
    }

    public function getPath()
    {
        return $this->path;
    }

    public function setPath($path)
    {
        try {
            $path = \trim($path, '/');
            $this->path = $this->storage . "/" . $path . '/';
            if (!file_exists($this->path)) {
                @mkdir($this->path, 0777, true);
            }
        } catch (\Throwable $th) {
            throw new \Exception($th->getMessage(), $th->getCode(), $th);
        }

        return $this;
    }

    public function files(string $ext = '*')
    {
        $files =  glob($this->path . $ext);

        usort(
            $files,
            function ($file1, $file2) {
                return filemtime($file2) <=> filemtime($file1);
            }
        );
        $return = [];
        foreach ($files as $file) {
            $return[] = str_replace($this->path, '', $file);
        }
        return $return;
    }

    public function fileExists($file)
    {
        return file_exists($this->path . $file);
    }

    public function isFile($file)
    {
        return is_file($this->path . $file);
    }

    public function isDirectory($file)
    {
        return is_dir($this->path . $file);
    }

    public function upload($filename, $file)
    {
        return \move_uploaded_file($file['tmp_name'], $this->path . $filename);
    }

    public function getContents($file)
    {
        return file_get_contents($this->path . $file);
    }

    public function setContents($file, $content)
    {
        return file_put_contents($this->path . $file, $content);
    }

    public function fileMtime($file)
    {
        return filemtime($this->path . $file);
    }

    public function fileCtime($file)
    {
        return filectime($this->path . $file);
    }

    public function fileSize($file)
    {
        return \filesize($this->path . $file);
    }

    public function unlink($file)
    {
        return unlink($this->path . $file);
    }

    public function delete($file)
    {
        return unlink($this->path . $file);
    }

    public function chmod($file, $mode)
    {
        return \chmod($this->path . $file, $mode);
    }

    public function realPath($file)
    {
        $baseName = basename($this->storage);
        $path = \explode($baseName, $this->path . $file);
        $file = $path[1];
        return '/' . $baseName . $file;
    }

    public function filePath($file, $exclude = '')
    {
        $baseName = basename($this->storage);
        $path = \explode($baseName, $this->path . $file);
        $file = $path[1];
        if ($exclude) {
            $file = str_replace($exclude, '', $file);
        }
        return ltrim($file, '/');
    }

    public function folder($file, $exclude = '')
    {
        $baseName = basename($this->storage);
        $path = \explode($baseName, $this->path . $file);
        $file = $path[1];
        $folder = \dirname($file);
        if ($exclude) {
            $folder = str_replace($exclude, '', $folder);
        }
        return ltrim($folder, '/');
    }

    public function fullPath($file)
    {
        return $this->path . $file;
    }

    public function fileUrl($file)
    {
        $host = \getenv('CDN') . '/';
        return $host . ltrim($this->realPath($file), '/');
    }

    public function uploadingFiles($uploadField = "images")
    {
        $file_post = isset($_FILES[$uploadField]) ? $_FILES[$uploadField] : null;
        if (!$file_post) return [];

        if (!is_array($file_post['name'])) {
            return $file_post;
        }

        $file_count = is_array($file_post['name']) ? count($file_post['name']) : 1;
        $file_ary = [];
        $file_keys = array_keys($file_post);

        for ($i = 0; $i < $file_count; $i++) {
            foreach ($file_keys as $key) {
                $file_ary[$i][$key] = $file_post[$key][$i];
            }
        }

        return $file_ary;
    }
}
