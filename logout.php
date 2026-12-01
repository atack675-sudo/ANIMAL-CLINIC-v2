<?php
// logout.php - end the session and return to the public landing page
require_once __DIR__ . '/includes/auth.php';

$sessionContext = auth_session_context();
destroy_auth_session($sessionContext);

header('Location: index.php');
exit;