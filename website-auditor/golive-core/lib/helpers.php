<?php

declare(strict_types=1);

function app_config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/../config/config.php';
    }
    if (!$key) return $config;
    $parts = explode('.', $key);
    $value = $config;
    foreach ($parts as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) return $default;
        $value = $value[$part];
    }
    return $value;
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect_to(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function normalize_url(string $url): string
{
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    return rtrim($url, '/');
}

function validate_url_input(string $url): bool
{
    return filter_var(normalize_url($url), FILTER_VALIDATE_URL) !== false;
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'passed' => 'badge-passed',
        'failed' => 'badge-failed',
        'warning' => 'badge-warning',
        'manual' => 'badge-manual',
        'skipped' => 'badge-skipped',
        'running' => 'badge-warning',
        'pending' => 'badge-warning',
        'discovering' => 'badge-warning',
        'needs_sitemap' => 'badge-manual',
        'completed' => 'badge-passed',
        'cancelled' => 'badge-skipped',
        default => 'badge-manual',
    };
}

function priority_badge_class(string $priority): string
{
    return match ($priority) {
        'critical' => 'priority-critical',
        'high' => 'priority-high',
        'medium' => 'priority-medium',
        'low' => 'priority-low',
        default => 'priority-low',
    };
}

function status_icon(string $status): string
{
    return match ($status) {
        'passed' => '✓',
        'failed' => '✗',
        'warning' => '⚠',
        'manual' => '◎',
        'skipped' => '–',
        'needs_sitemap' => '◎',
        'discovering' => '…',
        'running' => '…',
        'completed' => '✓',
        'cancelled' => '–',
        default => '?',
    };
}

function json_response(array $data): never
{
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function now_sql(): string
{
    return date('Y-m-d H:i:s');
}
