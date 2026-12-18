<?php

declare(strict_types=1);

namespace GrugletDB;

// SPDX-License-Identifier: LGPL-3.0-only
/** Single lookup point for GRUGLETDB_* and AWS configuration. */
final class Environment {
    public static function get(string $name): string | false {
        return getenv($name);
    }
}
