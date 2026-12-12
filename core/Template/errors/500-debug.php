<?php


function getCodeSnippet(string $file, int $line, int $contextLines = 8): ?array
{
    if (!file_exists($file) || !is_readable($file)) {
        return null;
    }

    $lines = file($file, FILE_IGNORE_NEW_LINES);
    $totalLines = count($lines);

    $start = max(1, $line - $contextLines);
    $end = min($totalLines, $line + $contextLines);

    $snippetLines = [];
    for ($i = $start - 1; $i < $end; $i++) {
        $snippetLines[] = $lines[$i];
    }

    $minIndent = null;
    foreach ($snippetLines as $lineContent) {
        if (trim($lineContent) === '') continue;

        preg_match('/^\s*/', $lineContent, $matches);
        $indent = strlen($matches[0]);

        if ($minIndent === null || $indent < $minIndent) {
            $minIndent = $indent;
        }
    }

    $snippet = '';
    foreach ($snippetLines as $i => $lineContent) {
        $currentLineNum = $start + $i;
        $isErrorLine = ($currentLineNum === $line);

        $trimmedLine = ($minIndent > 0) ? substr($lineContent, $minIndent) : $lineContent;
        $escapedLine = htmlspecialchars($trimmedLine, ENT_QUOTES, 'UTF-8');

        $snippet .= '<span class="line' . ($isErrorLine ? ' highlight' : '') . '">';
        $snippet .= '<span class="line-number">' . $currentLineNum . '</span>';
        $snippet .= '<code>' . $escapedLine . '</code>';
        $snippet .= '</span>';
    }

    return ['code' => $snippet, 'startLine' => $start];
}


function renderVariable($var, $depth = 0): string
{
    $maxDepth = 10;
    $maxStringLength = 1024;
    $maxArrayElements = 256;

    if ($depth >= $maxDepth) {
        if (is_object($var)) {
            return '<span class="var-type">object</span>(' . get_class($var) . ') <i>*Max depth reached*</i>';
        }
        if (is_array($var)) {
            return '<span class="var-type">array</span>(' . count($var) . ') <i>*Max depth reached*</i>';
        }
        return '<span class="var-string">"..."</span>';
    }

    if (is_null($var)) {
        return '<span class="var-null">null</span>';
    }
    if (is_bool($var)) {
        return '<span class="var-bool">' . ($var ? 'true' : 'false') . '</span>';
    }
    if (is_string($var)) {
        $len = strlen($var);
        if ($len > $maxStringLength) {
            return '<span class="var-string" title="' . htmlspecialchars($var) . '">"' . htmlspecialchars(substr($var, 0, $maxStringLength)) . '..."</span> <span class="var-type">string(' . $len . ')</span>';
        }
        return '<span class="var-string">"' . htmlspecialchars($var) . '"</span>';
    }
    if (is_int($var) || is_float($var)) {
        return '<span class="var-numeric">' . $var . '</span>';
    }
    if (is_array($var)) {
        $count = count($var);
        $output = '<div class="var-array-wrapper"><span class="var-type">array</span> (' . $count . ') <span class="collapser"></span><ul>';
        $i = 0;
        foreach ($var as $key => $value) {
            if ($i++ >= $maxArrayElements) {
                $output .= '<li>... (' . ($count - $maxArrayElements) . ' more)</li>';
                break;
            }
            $output .= '<li><span class="array-key">' . htmlspecialchars($key) . '</span> => ' . renderVariable($value, $depth + 1) . '</li>';
        }
        $output .= '</ul></div>';
        return $output;
    }
    if (is_object($var)) {
        $class = get_class($var);
        $output = '<div class="var-object-wrapper"><span class="var-type">object</span> (' . $class . ') <span class="collapser"></span><ul>';
        foreach ((array)$var as $key => $value) {
            $key = trim(str_replace($class, '', $key));
            $output .= '<li><span class="object-key">' . htmlspecialchars($key) . '</span>: ' . renderVariable($value, $depth + 1) . '</li>';
        }
        $output .= '</ul></div>';
        return $output;
    }
    return '<span>' . htmlspecialchars(print_r($var, true)) . '</span>';
}

function getUndefinedVariable($message)
{
    if (preg_match('/Undefined variable? \$?(\w+)/', $message, $matches)) {
        return '$' . $matches[1];
    }
    return null;
}

function getAccesstoUndeclaredStaticProperty($message)
{
    if (preg_match('/Access to undeclared static property (.*)/', $message, $matches)) {
        return $matches[1];
    }
    return null;
}

function getSuggestion(Throwable $e): ?string
{
    $message = $e->getMessage();
    return match (true) {
        str_contains($message, 'Undefined variable') => "You are using an undefined variable. Check the <b>" . getUndefinedVariable($message) . "</b> variable for typos.",
        str_contains($message, 'Class') && str_contains($message, 'not found') => "The class definition could not be found. Check the class name, file path, or your autoload configuration.",
        str_contains($message, 'Call to undefined function') => "An undefined function was called. Check the function name or ensure it is correctly defined or included.",
        str_contains($message, 'Access to undeclared static property') => "An attempt was made to access an undeclared static property. Check the <b>" . getAccesstoUndeclaredStaticProperty($message) . "</b> property name or ensure it is correctly defined or included.",
        default => null
    };
}

function formatTraceData(Throwable $e): array
{
    $traces = [];
    $currentException = $e;
    while ($currentException) {
        $trace_data = $currentException->getTrace();
        array_unshift($trace_data, [
            'file' => $currentException->getFile(),
            'line' => $currentException->getLine(),
            'function' => '{main}',
            'args' => []
        ]);

        $traces[] = [
            'message' => $currentException->getMessage(),
            'class' => get_class($currentException),
            'code' => $currentException->getCode(),
            'trace' => $trace_data
        ];

        $currentException = $currentException->getPrevious();
    }

    return $traces;
}

function errorDefineFromSeverityCode($severity)
{
    $errorDefines = [
        1 => "Error",
        2 => "Warning",
        4 => "Parse Error",
        8 => "Notice",
        16 => "PHP Core Error",
        32 => "PHP Core Warning",
        64 => "Compile Error",
        128 => "Compile Warning",
        256 => "Error",
        512 => "Warning",
        1024 => "Notice",
    ];
    return isset($errorDefines[$severity]) ? $errorDefines[$severity] : "Error";
}

function getRealPath($file)
{
    return str_replace(BASE_PATH, "", $file);
}

function openFileLink($file, $line)
{

    $f = getRealPath($file);
    if (!getenv('DEV_LOCAL_PATH')) {
        return null;
    }
    $localPath = getenv('DEV_LOCAL_PATH');
    if (str_ends_with(getenv('DEV_LOCAL_PATH'), "/") || str_ends_with(getenv('DEV_LOCAL_PATH'), "\\")) {
        $localPath = substr($localPath, 0, strlen($localPath) - 1);
    }
    $file =  $localPath . $f;
    $ide = getenv('DEV_IDE') ?? 'vscode';
    $opener = "://file/$file:$line";
    switch ($ide) {
        case 'sublime':
        case 'emacs':
        case 'vim':
        case 'nvim':
        case 'textmate':
            $opener = "://open?url=file://$file&line=$line";
            break;

        case 'atom':
            $opener = "://core/open/file?filename=$file&line=$line";
            break;

        case 'phpstorm':
        case 'webstorm':
        case 'idea':
        case 'pycharm':
        case 'android-studio':
        case 'xcode':
        case 'eclipse':
        case 'netbeans':
        case 'devenv':
            $opener = "://open?file=$file&line=$line";
            break;
    }
    return $ide . $opener;
}

$exceptionChain = formatTraceData($e);
?>
<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo __('debug.error'); ?>: <?php echo htmlspecialchars($e->getMessage()); ?></title>
    <style>
        :root {
            --bg-color: #121212;
            --text-color: #e0e0e0;
            --bg-surface: #1e1e1e;
            --bg-header: #c53030;
            --border-color: #333;
            --highlight-bg: rgba(239, 68, 68, 0.2);
            --accent-color: var(--danger);
            --text-muted: #888;
            --code-bg: #2d2d2d;
            --key-color: #9cdcfe;
            --panel-bg: #2d2d2d;
            --panel-border: #444;
        }

        html[data-theme="light"] {
            --bg-color: #f8f9fa;
            --text-color: #212529;
            --bg-surface: #ffffff;
            --bg-header: #dc3545;
            --border-color: #dee2e6;
            --highlight-bg: rgba(220, 53, 69, 0.1);
            --accent-color: #dc3545;
            --text-muted: #6c757d;
            --code-bg: #f1f3f5;
            --key-color: #0056b3;
            --panel-bg: #e9ecef;
            --panel-border: #adb5bd;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial,
                sans-serif;
            background-color: var(--bg-color);
            color: var(--text-color);
            margin: 0;
            line-height: 1.6;
            font-size: 16px;
        }

        .container {
            max-width: 1200px;
            margin: max(3%, 1rem) auto;
            padding: 0 3%;
        }

        .header {
            background-color: var(--bg-header);
            color: #fff;
            padding: 3%;
            border-radius: 8px 8px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .header h1 {
            margin: 0;
            font-size: 1.8em;
        }

        .header p {
            margin: 5px 0 0;
            font-family: monospace;
            opacity: 0.9;
        }

        .theme-switcher {
            font-size: 24px;
            cursor: pointer;
            user-select: none;
        }

        .content-wrapper {
            background-color: var(--bg-surface);
            padding: 0;
            border-radius: 0 0 8px 8px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.2);
        }

        .tabs {
            display: flex;
            border-bottom: 2px solid var(--border-color);
            padding: 0 20px;
        }

        .tab {
            padding: 12px 20px;
            cursor: pointer;
            background: none;
            border: none;
            color: var(--text-muted);
            font-size: 1em;
            border-bottom: 3px solid transparent;
            transition: all 0.2s ease-in-out;
        }

        .tab.active {
            color: var(--text-color);
            border-bottom-color: var(--accent-color);
            font-weight: 600;
        }

        .tab-content {
            display: none;
            padding: 20px;
        }

        .tab-content.active {
            display: block;
        }

        .stack-trace .frame {
            border: 1px solid var(--border-color);
            border-radius: 6px;
            margin-bottom: 1rem;
            overflow: hidden;
        }

        .frame-header {
            padding: 12px 15px;
            background-color: rgba(0, 0, 0, 0.1);
            cursor: pointer;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: relative;
        }

        .frame-header>span {
            position: absolute;
            right: 8px;
            top: 8px;
        }

        .frame-header>div {
            width: 99%;
            display: flex;
            flex-direction: column;
        }

        .frame-header:hover {
            background-color: rgba(0, 0, 0, 0.2);
        }

        .frame-header h3 {
            margin: 0;
            font-size: 1.1em;
            font-weight: 500;
        }

        .frame-header .file-path {
            font-family: monospace;
            font-size: 0.9em;
            color: var(--text-muted);
            max-width: 98%;
        }

        .frame-header .file-path a {
            color: var(--text-muted);
            text-decoration: none;
            max-width: 100%;
            display: inline-block;
            word-break: break-word;
        }

        .frame-header .file-path a:hover {
            text-decoration: underline;
        }

        .frame-content {
            display: none;
        }

        .frame.active .frame-content {
            display: block;
        }

        .frame.active .frame-header .collapser-icon::before {
            content: "▾";
        }

        .collapser-icon::before {
            content: "▸";
            display: inline-block;
            margin-right: 8px;
            font-size: 0.8em;
        }

        .arguments {
            padding: 15px;
            border-bottom: 1px solid var(--border-color);
            background: var(--bg-surface);
        }

        .arguments h4 {
            margin: 0 0 10px 0;
            font-size: 1em;
            color: var(--text-muted);
        }

        pre.code-viewer {
            margin: 0;
            font-size: 14px;
            line-height: 1.5;
            background-color: var(--code-bg) !important;
            padding: 1em 0;
            overflow-x: auto;
        }

        .line {
            display: flex;
        }

        .line-number {
            display: inline-block;
            width: 30px;
            color: var(--text-muted);
            text-align: right;
            margin-right: 10px;
            user-select: none;
            flex-shrink: 0;
        }

        .line.highlight {
            background-color: var(--highlight-bg);
        }

        .line.highlight .line-number {
            color: var(--text-color);
            font-weight: bold;
        }

        .filter-box {
            margin-bottom: 1rem;
        }

        .filter-input {
            width: 100%;
            padding: 10px;
            background: var(--code-bg);
            border: 1px solid var(--border-color);
            border-radius: 4px;
            color: var(--text-color);
            font-size: 1em;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 1.5rem;
        }

        th,
        td {
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid var(--border-color);
        }

        th {
            background-color: rgba(0, 0, 0, 0.1);
        }

        td:first-child {
            font-weight: bold;
            color: var(--key-color);
            width: 25%;
            font-family: monospace;
            word-break: break-all;
        }

        .var-null {
            color: #f97316;
        }

        .var-bool {
            color: #8b5cf6;
        }

        .var-numeric {
            color: var(--success);
        }

        .var-string {
            color: #38bdf8;
        }

        .var-type {
            font-weight: bold;
            color: var(--text-muted);
        }

        .var-array-wrapper ul,
        .var-object-wrapper ul {
            list-style: none;
            padding-left: 20px;
            margin: 5px 0;
            border-left: 2px solid var(--border-color);
        }

        .var-array-wrapper ul,
        .var-object-wrapper ul {
            display: none;
        }

        .var-array-wrapper.expanded>ul,
        .var-object-wrapper.expanded>ul {
            display: block;
        }

        .collapser {
            cursor: pointer;
            display: inline-block;
            width: 16px;
            height: 16px;
            text-align: center;
            color: var(--text-muted);
            border: 1px solid var(--border-color);
            border-radius: 4px;
            user-select: none;
            margin-right: 5px;
        }

        .collapser::before {
            content: "+";
        }

        .expanded .collapser::before {
            content: "−";
        }

        .array-key,
        .object-key {
            color: var(--key-color);
        }

        .clipboard-btn {
            background: var(--code-bg);
            border: 1px solid var(--panel-border);
            color: var(--text-muted);
            border-radius: 4px;
            padding: 4px 8px;
            cursor: pointer;
            margin-left: 10px;
            font-size: 0.8em;
            transition: all 0.2s ease-in-out;
        }

        .clipboard-btn:hover {
            background: var(--panel-border);
        }

        .info-panel {
            background: var(--panel-bg);
            border: 1px solid var(--panel-border);
            border-radius: 6px;
            padding: 15px;
            margin-bottom: 1rem;
        }

        .info-panel h4 {
            margin-top: 0;
            border-bottom: 1px solid var(--panel-border);
            padding-bottom: 8px;
            margin-bottom: 12px;
            font-weight: 500;
        }

        .suggestion {
            background-color: #1a2734;
            color: #4dc0b5;
            padding: 15px;
            border-left: 4px solid #4dc0b5;
            margin-bottom: 1rem;
            border-radius: 4px;
        }

        .suggestion h4 {
            margin: 0;
        }

        .suggestion p {
            margin: 0;
        }

        .logInfo {
            display: flex;
            width: 90%;
            justify-content: space-between;
            flex-direction: row;
            font-size: 11px;
        }

        .logInfo b {
            min-width: 90px;
            text-align: unset;
            font-size: 16px;
        }

        .header>div:first-child {
            width: 100%;
        }

        .logInfo span.log-data {
            margin-right: auto;
            font-size: 15px;
            background: #00000094;
            padding: 4px;
            cursor: pointer;
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="header">
            <div>
                <h1><?php echo __(errorDefineFromSeverityCode($e->getCode())); ?></h1>
                <p><?php echo $e->getMessage(); ?></p>
                <?php if (isset($errorRandomID)): ?>
                    <p class="logInfo">
                        <b><?php echo __('debug.log_id'); ?>:</b>
                        <span class="log-data"><?php echo $errorRandomID; ?></span>
                    </p>
                    <p class="logInfo">
                        <b><?php echo __('debug.log_file'); ?>:</b>
                        <span class="log-data"><?php echo $log["file"]; ?></span>
                    </p>
                <?php endif; ?>
            </div>
            <div class="theme-switcher" id="theme-toggle">🌗</div>
        </div>

        <div class="content-wrapper">
            <div class="tabs">
                <button class="tab active" data-tab="exception"><?php echo __('debug.tab_exception'); ?></button>
                <button class="tab" data-tab="request"><?php echo __('debug.tab_request'); ?></button>
                <button class="tab" data-tab="app"><?php echo __('debug.tab_app'); ?></button>
            </div>

            <div id="exception" class="tab-content active">
                <?php $suggestion = getSuggestion($e);
                if ($suggestion): ?>
                    <div class="suggestion">
                        <h4><?php echo __('debug.suggestion'); ?></h4>
                        <p><?php echo $suggestion ?></p>
                    </div>
                <?php endif; ?>
                <div class="stack-trace">
                    <?php foreach ($exceptionChain as $chainIndex => $chainItem): ?>
                        <?php if ($chainIndex > 0): ?>
                            <h3 style="margin-top: 2rem; color: var(--text-muted); font-weight: normal;"><?php echo __('debug.previous_exception'); ?>: <?php echo $chainItem['class']; ?></h3>
                        <?php endif; ?>
                        <?php foreach ($chainItem['trace'] as $index => $trace): ?>
                            <div class="frame <?php echo ($chainIndex === 0 && $index === 0) ? 'active' : ''; ?>">
                                <div class="frame-header">
                                    <div>
                                        <h3>
                                            <span class="collapser-icon"></span>
                                            <?php echo $trace['class'] ?? ''; ?><?php echo $trace['type'] ?? '';; ?><?php echo $trace['function']; ?>
                                        </h3>
                                        <?php if (isset($trace['file'])): ?>
                                            <div class="file-path">
                                                <a href="<?php echo openFileLink($trace['file'], $trace['line']); ?>" title="Open in Editor"><?php echo getRealPath($trace['file']); ?>:<?php echo $trace['line']; ?></a>
                                                <button class="clipboard-btn">Copy</button>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <span>#<?php echo $index; ?></span>
                                </div>
                                <div class="frame-content">
                                    <?php if (!empty($trace['args'])): ?>
                                        <div class="arguments">
                                            <h4><?php echo __('debug.arguments'); ?></h4>
                                            <?php echo renderVariable($trace['args']); ?>
                                        </div>
                                    <?php endif; ?>
                                    <?php
                                    $snippetData = isset($trace['file']) ? getCodeSnippet($trace['file'], $trace['line']) : null;
                                    if ($snippetData):
                                    ?>
                                        <pre class="code-viewer"><div data-start-line="<?php echo $snippetData['startLine']; ?>"><?php echo $snippetData['code']; ?></div></pre>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <div id="request" class="tab-content">
                <div class="filter-box">
                    <input type="text" class="filter-input" data-table-id="request-tables" placeholder="Search request data...">
                </div>
                <div id="request-tables">
                    <h3>GET</h3>
                    <?php if (!empty($_GET)): ?>
                        <table><?php foreach ($_GET as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <?php else: ?><p><?php echo __('debug.no_data'); ?></p><?php endif; ?>
                    <h3>POST</h3>
                    <?php if (!empty($_POST)): ?>
                        <table><?php foreach ($_POST as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <?php else: ?><p><?php echo __('debug.no_data'); ?></p><?php endif; ?>
                    <h3><?php echo __('debug.headers'); ?></h3>
                    <?php $headers = getallheaders();
                    if (!empty($headers)): ?>
                        <table><?php foreach ($headers as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <?php else: ?><p><?php echo __('debug.no_data'); ?></p><?php endif; ?>
                </div>
            </div>

            <div id="app" class="tab-content">
                <div class="filter-box">
                    <input type="text" class="filter-input" data-table-id="app-tables" placeholder="Search environment data...">
                </div>
                <div id="app-tables">
                    <h3><?php echo __('debug.session'); ?></h3>
                    <?php if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION)): ?>
                        <table><?php foreach ($_SESSION as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <?php else: ?><p><?php echo __('debug.no_data'); ?></p><?php endif; ?>
                    <h3><?php echo __('debug.cookies'); ?></h3>
                    <?php if (!empty($_COOKIE)): ?>
                        <table><?php foreach ($_COOKIE as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <?php else: ?><p><?php echo __('debug.no_data'); ?></p><?php endif; ?>
                    <h3><?php echo __('debug.server'); ?></h3>
                    <table><?php foreach ($_SERVER as $k => $v) echo "<tr><td>" . $k . "</td><td>" . renderVariable($v) . "</td></tr>"; ?></table>
                    <h3><?php echo __('debug.php_info'); ?></h3>
                    <table>
                        <tr>
                            <td>PHP Version</td>
                            <td><?php echo PHP_VERSION; ?></td>
                        </tr>
                        <tr>
                            <td>Memory Limit</td>
                            <td><?php echo ini_get('memory_limit'); ?></td>
                        </tr>
                        <tr>
                            <td>Max Execution Time</td>
                            <td><?php echo ini_get('max_execution_time'); ?>s</td>
                        </tr>
                        <tr>
                            <td>Defined Constants</td>
                            <td><?php echo count(get_defined_constants()); ?> constants</td>
                        </tr>
                        <tr>
                            <td>Loaded Modules</td>
                            <td><?php echo implode(', ', get_loaded_extensions()); ?></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const tabs = document.querySelectorAll('.tab');
            const tabContents = document.querySelectorAll('.tab-content');
            tabs.forEach(tab => {
                tab.addEventListener('click', () => {
                    tabs.forEach(t => t.classList.remove('active'));
                    tab.classList.add('active');
                    tabContents.forEach(c => c.classList.remove('active'));
                    document.getElementById(tab.dataset.tab).classList.add('active');
                });
            });

            const frameHeaders = document.querySelectorAll('.frame-header');
            frameHeaders.forEach(header => {
                header.addEventListener('click', (e) => {
                    if (e.target.nodeName === "A") {
                        return;
                    }
                    header.parentElement.classList.toggle('active');
                });
            });

            document.body.addEventListener('click', e => {
                if (e.target.classList.contains('collapser')) {
                    e.target.parentElement.classList.toggle('expanded');
                }
            });

            const filterInputs = document.querySelectorAll('.filter-input');
            filterInputs.forEach(input => {
                input.addEventListener('keyup', () => {
                    const searchTerm = input.value.toLowerCase();
                    const tableContainer = document.getElementById(input.dataset.tableId);
                    const rows = tableContainer.querySelectorAll('table tr');
                    rows.forEach(row => {
                        row.style.display = row.textContent.toLowerCase().includes(searchTerm) ? '' : 'none';
                    });
                });
            });

            const themeToggle = document.getElementById('theme-toggle');
            const currentTheme = localStorage.getItem('theme') || 'dark';
            document.documentElement.setAttribute('data-theme', currentTheme);

            themeToggle.addEventListener('click', () => {
                let newTheme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
                document.documentElement.setAttribute('data-theme', newTheme);
                localStorage.setItem('theme', newTheme);
            });

            document.querySelectorAll('.clipboard-btn').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();

                    const frame = btn.closest('.frame');
                    const functionName = frame.querySelector('.frame-header h3').textContent.trim();
                    const filePathElement = frame.querySelector('.file-path a');
                    const fileDetails = filePathElement ? filePathElement.textContent : 'File details not available.';
                    const mainErrorMessage = document.querySelector('.header p').textContent.trim();

                    const highlightedLine = frame.querySelector('.line.highlight code');
                    const codeSnippet = highlightedLine ? highlightedLine.textContent.trim() : 'Code snippet not available.';

                    const textToCopy = `Error:\nMessage: ${mainErrorMessage}\nFunction: ${functionName}\nFile: ${fileDetails}\n\nCode Snippet:\n\`\`\`php\n${codeSnippet}\n\`\`\``;

                    navigator.clipboard.writeText(textToCopy).then(() => {
                        const originalText = btn.textContent;
                        btn.textContent = 'Copied!';
                        setTimeout(() => {
                            btn.textContent = originalText;
                        }, 2000);
                    }).catch(err => {
                        console.error('Copy failed: ', err);
                    });
                });
            });
        });
    </script>
</body>

</html>