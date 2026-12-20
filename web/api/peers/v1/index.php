<?php
/**
 * /api/peers/v1/ — StackSmith federation API.
 * Both bearer-auth (peer reads) and session-auth (admin) routes live here.
 * Content-Type: application/json ONLY.
 */
require_once __DIR__ . "/../../../app/inc/api/SsPeersApi.class.php";
(new SsPeersApi())->run();
