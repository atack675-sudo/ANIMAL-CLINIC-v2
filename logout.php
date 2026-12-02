<?php
// logout.php - end the session and return to the public landing page
require_once __DIR__ . '/includes/auth.php';

$sessionContext = auth_session_context();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit('Use the logout form to end this session.');
}

if (!csrf_valid(posted_string('csrf'))) {
    http_response_code(403);
    exit('Your session expired. Reload the page and try again.');
}

destroy_auth_session($sessionContext);

header('Location: index.php');
exit;