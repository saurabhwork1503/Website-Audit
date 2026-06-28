<?php

declare(strict_types=1);

function render_header(string $title = 'WebAudit Pro'): void
{
    $appName = app_config('app.name', 'WebAudit Pro');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . e($title) . '</title><link rel="stylesheet" href="assets/app.css"></head><body>';
    echo '<div class="nav"><div class="container nav-inner"><div class="brand">' . e($appName) . ' <span>Core PHP</span></div><div><a href="index.php">New Scan</a><a href="history.php">History</a></div></div></div><main class="container">';
}

function render_footer(): void
{
    echo '</main><div class="container footer">Core PHP version. No Laravel, no Composer, no queue worker. Progress runs step-by-step through AJAX.</div></body></html>';
}
