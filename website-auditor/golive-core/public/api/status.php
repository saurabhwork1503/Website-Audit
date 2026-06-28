<?php
require __DIR__ . '/../../bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
json_response(ScanRunner::statusPayload($id));
