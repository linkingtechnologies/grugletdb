<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Experimental S3 and AWS KMS backends. Not production-qualified and not part of
// the local profile: nothing under src/ loads this file.
require_once __DIR__ . '/../src/GrugletDB.php';
require_once __DIR__ . '/src/S3Store.php';
require_once __DIR__ . '/src/AwsCloud.php';
require_once __DIR__ . '/src/RemoteGarbageCollector.php';
require_once __DIR__ . '/src/PortableBackup.php';
