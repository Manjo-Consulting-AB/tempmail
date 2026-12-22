<?php
// config.php first: it fixes the session cookie parameters (HttpOnly,
// SameSite, Secure), which only apply to a session started after it.
require_once __DIR__ . '/config.php';
session_start();
// A suspended account is signed out before anything trusts the session.
if (function_exists('proSessionEndIfSuspended')) {
    proSessionEndIfSuspended();
}

if (!isset($_SESSION['pro_user_id']) || !$_SESSION['pro_user_id']) {
    header('Location: pro_login.php');
    exit;
}

if (!proUserIsPro((int)$_SESSION['pro_user_id'])) {
    http_response_code(403);
    echo 'Pro required';
    exit;
}

$agentPath = __DIR__ . '/client/agent/agent.php';
if (!is_file($agentPath) || !is_readable($agentPath)) {
    http_response_code(404);
    echo 'agent.php not found';
    exit;
}

// Each download carries the signed-in user's verification key: the installed
// agent accepts only requests signed with it.
require_once __DIR__ . '/client/backend/bootstrap.php';
$keys = clientBackendEnsureUserSigningKeys((int) $_SESSION['pro_user_id']);
$source = file_get_contents($agentPath);
$agent = is_array($keys) && is_string($source) ? clientBackendRenderAgentDownload($source, $keys['public_pem']) : null;
if ($agent === null) {
    http_response_code(503);
    echo 'The agent cannot be prepared right now. Please try again later or contact support.';
    exit;
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="agent.php"');
header('Content-Length: ' . strlen($agent));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

echo $agent;
exit;
