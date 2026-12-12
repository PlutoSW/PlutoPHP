<?php

require dirname(__DIR__) . '/core/bootstrap.php';

use Pluto\Template\Template;

function templateCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$runtime = sys_get_temp_dir() . '/pluto-template-' . bin2hex(random_bytes(12));
$views = $runtime . '/views';
$cache = $runtime . '/cache';
mkdir($views . '/partials', 0700, true);
mkdir($cache, 0700, true);

$template = static function () use ($views, $cache): Template {
    $instance = (new ReflectionClass(Template::class))->newInstanceWithoutConstructor();
    foreach (['viewsPath' => $views . '/', 'cachePath' => $cache . '/'] as $name => $value) {
        $property = new ReflectionProperty(Template::class, $name);
        $property->setValue($instance, $value);
    }
    return $instance;
};

try {
    file_put_contents($views . '/escaping.phtml', '<p>{{ $name }}</p>');
    $rendered = $template()->render('escaping', ['name' => '<script>alert("x")</script>']);
    templateCheck(
        $rendered === '<p>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;</p>',
        'Template output was not HTML-escaped'
    );

    file_put_contents($views . '/partials/label.phtml', '<b>{{ $label }}</b>');
    file_put_contents($views . '/with_include.phtml', '@include(\'partials.label\', [\'label\' => $label])');
    $included = $template()->render('with_include', ['label' => 'Included']);
    templateCheck($included === '<b>Included</b>', 'Template include did not render its provided data');
} finally {
    foreach (glob($cache . '/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (glob($views . '/partials/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (glob($views . '/*') ?: [] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($views . '/partials');
    rmdir($views);
    rmdir($cache);
    rmdir($runtime);
}

echo "Template tests passed\n";
