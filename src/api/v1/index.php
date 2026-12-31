<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

// API v1 entry point. The shared router keeps the original OFFSET contract;
// /api/v2 is the cursor-based surface.
require_once __DIR__ . '/../../includes/api_router.php';

api_handle_request('v1');
