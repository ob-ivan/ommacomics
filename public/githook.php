<?php
const LOG_DIR = __DIR__ . '/../var/log';
const DEPLOY_REQUEST_PATH = __DIR__ . '/../var/deploy.request';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

$secret = getenv('GITHUB_WEBHOOK_SECRET');
if (!$secret) {
    http_response_code(503);
    exit;
}

$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
if (!hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $signature)) {
    http_response_code(401);
    exit;
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/x-www-form-urlencoded') === 0) {
    parse_str($body, $form);
    $body = is_string($form['payload'] ?? null) ? $form['payload'] : '';
}
$payload = json_decode($body, true);
if (!is_array($payload)) {
    http_response_code(400);
    exit;
}

$event = $_SERVER['HTTP_X_GITHUB_EVENT'] ?? '';
$deploy = ($event === 'push'
        && ($payload['ref'] ?? '') === 'refs/heads/master'
        && empty($payload['deleted']))
    || ($event === 'pull_request'
        && ($payload['action'] ?? '') === 'closed'
        && ($payload['pull_request']['merged'] ?? false) === true
        && ($payload['pull_request']['base']['ref'] ?? '') === 'master');

header('Content-Type: text/plain; charset=utf-8');

if ($deploy) {
    if (!is_dir(LOG_DIR) && !mkdir(LOG_DIR, 0775, true) && !is_dir(LOG_DIR)) {
        http_response_code(500);
        exit;
    }
    if (file_put_contents(DEPLOY_REQUEST_PATH, '', LOCK_EX) === false) {
        http_response_code(500);
        exit;
    }
    file_put_contents(LOG_DIR . '/githook.log', '[' . date('Y-m-d H:i:s') . '] Deployment requested by ' . $event . "\n", FILE_APPEND | LOCK_EX);
    echo "Deployment requested.\n";
} elseif ($event === 'push') {
    echo "Ignored: push must update refs/heads/master without deleting it.\n";
} elseif ($event === 'pull_request') {
    echo "Ignored: pull request must be closed and merged into master.\n";
} else {
    echo "Ignored: unsupported or missing X-GitHub-Event header.\n";
}
