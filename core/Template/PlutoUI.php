<?php

namespace Pluto\Template;

class PlutoUI
{
    private \Pluto\Response $response;

    public function __construct(\Pluto\Request $request, \Pluto\Response $response)
    {
        $this->response = $response;
    }
    private function read(string $dir, string $file): string
    {
        $base = realpath(BASE_PATH . '/app/assets/' . $dir);
        $path = $base ? realpath($base . '/' . $file) : false;
        if (!$path || !str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
            http_response_code(404);
            exit;
        }
        return file_get_contents($path);
    }
    public function styles($style)
    {
        $content = $this->read('css', $style);
        if (\getenv('MINIFY') === 'true') {
            $content = preg_replace('/\/\*(.|\s)*?\*\//', '', $content);
            $content = preg_replace('/\s*([{}|;,])\s*/', '$1', $content);
            $content = preg_replace('/\s\s+/', ' ', $content);
        }
        return $this->response->css($content);
    }

    public function scripts($script)
    {
        $content = $this->read('js', $script);
        if (\getenv('MINIFY') === 'true') {
            $content = Minifier\JSMinifier::minifyCode($content);
        }
        return $this->response->script($content);
    }
}
