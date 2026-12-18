<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Native public bootstrap: the local profile. Persisted protocol labels are unchanged.
// Distributed backends are separate and unqualified: experimental/distributed.php.
require_once __DIR__ . '/Sql.php';
require_once __DIR__ . '/Backup.php';
require_once __DIR__ . '/Integrity.php';
require_once __DIR__ . '/Operations.php';
require_once __DIR__ . '/KeyEnvelope.php';
require_once __DIR__ . '/DomainMigration.php';
require_once __DIR__ . '/GcmBudget.php';
