<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

// API v2 entry point: cursor pagination. OFFSET is rejected.
require_once __DIR__ . '/../../includes/api_router.php';

api_handle_request('v2');
