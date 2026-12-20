<?php
/**
 * /api/iam/v1/ — IAM & Active Directory API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/IamApi.class.php';
(new IamApi())->run();
