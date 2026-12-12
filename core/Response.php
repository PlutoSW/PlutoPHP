<?php

namespace Pluto;

class Response
{
    protected string $content = '';
    protected string $cacheTime;
    protected string $ts = '';
    protected bool $cachable = false;
    private static ?self $instance = null;

    public function __construct()
    {
        $this->cacheTime = \getenv('ASSET_CACHE_TIME');
        if ($this->cacheTime) {
            $this->ts = gmdate("D, d M Y H:i:s", time() + (int)$this->cacheTime) . " GMT";
            $this->cachable = true;
        } else {
            $this->cachable = false;
            $this->ts = '';
        }
        $this->content = '';

        self::$instance = $this;
    }

    public static function getInstance(): Response
    {
        if (!self::$instance) {
            self::$instance = new Response();
        }
        return self::$instance;
    }

    /**
     * Sets the raw content of the response.
     *
     * @param string $content
     * @return self
     */
    public function setContent(string $content = ""): self
    {
        $this->content = $content;
        return $this;
    }
    public function setStatusCode(int $code)
    {
        http_response_code($code);
    }

    /**
     * Return JSON response.
     *
     * @param mixed $data
     * @param int $statusCode
     * @return string
     * @return self
     */
    public function json(mixed $data, int $statusCode = 200): self
    {
        $this->setStatusCode($statusCode);
        header('Content-Type: application/json');
        $this->content = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this;
    }

    public function apiSuccess(mixed $data, int $statusCode = 200): self
    {
        return $this->json(['success' => true, 'data' => $data], $statusCode);
    }

    public function apiError(string $message, int $statusCode = 400, array $details = []): self
    {
        return $this->json(['success' => false, 'error' => ['message' => $message, 'details' => $details]], $statusCode);
    }

    public function xml(string $xml): self
    {
        $this->setStatusCode(200);
        header('Content-Type: application/xml');
        if ($this->cachable) {
            header("Expires: $this->ts");
            header("Pragma: cache");
            header("Cache-Control: max-age=$this->cacheTime");
        }
        $this->content = $xml;
        return $this;
    }

    public function script(string $script): self
    {
        $this->setStatusCode(200);
        header('Content-Type: application/javascript');
        if ($this->cachable) {
            header("Expires: $this->ts");
            header("Pragma: cache");
            header("Cache-Control: max-age=$this->cacheTime");
        }
        $this->content = $script;
        return $this;
    }

    public function css(string $css): self
    {
        $this->setStatusCode(200);
        header('Content-Type: text/css');
        if ($this->cachable) {
            header("Expires: $this->ts");
            header("Pragma: cache");
            header("Cache-Control: max-age=$this->cacheTime");
        }
        $this->content = $css;
        return $this;
    }

    /**
     * Returns the View (HTML) response.
     *
     * @param string $view
     * @param array $data
     * @return string
     * @return self
     */
    public function view(string $view, array $data = [], int $statusCode = 200): self
    {
        $this->setStatusCode($statusCode);
        $this->content = view($view, $data);
        return $this;
    }

    public function redirect(string $url): self
    {
        $this->setStatusCode(301);
        header('Location: ' . $url);
        return $this;
    }

    public function reload(): self
    {
        $this->setStatusCode(303);
        header('Location: ' . request()->referrer());
        return $this;
    }


    public function download($filename, $content)
    {
        if (\file_exists($content)) {
            $content = file_get_contents($content);
        }
        ob_clean();

        header('Content-Type: text/vcard; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($content));
        header('Connection: close');
        echo $content;
        exit;
    }


    /**
     * When the response object is echoed as a string, it returns its content.
     * @return string
     */
    public function __toString(): string
    {
        return $this->content;
    }
}
