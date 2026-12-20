<?php
/**
 * /api/tasks/v1/ — Event Scheduler & Task Manager API v1
 * Content-Type: application/json ONLY
 */
require_once __DIR__ . '/../../../app/inc/api/TaskApi.class.php';
(new TaskApi())->run();
