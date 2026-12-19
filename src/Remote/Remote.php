<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
// Eager loader for the Remote backends (S3, AWS KMS, NFS tooling). EXPERIMENTAL:
// not production-qualified. src/GrugletDB.php also autoloads these classes on demand.
require_once __DIR__ . '/../GrugletDB.php';
require_once __DIR__ . '/S3Store.php';
require_once __DIR__ . '/AwsCloud.php';
require_once __DIR__ . '/RemoteGarbageCollector.php';
require_once __DIR__ . '/PortableBackup.php';