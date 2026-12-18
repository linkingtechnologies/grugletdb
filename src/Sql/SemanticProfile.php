<?php
declare(strict_types=1);
namespace GrugletDB\Sql;
// SPDX-License-Identifier: LGPL-3.0-only
require_once __DIR__.'/Values.php';

/**
 * Native semantic contract shared by planner and evaluator.
 * Deliberately fixed until catalog/index semantic identity can be enforced.
 */
final class SemanticProfile {
    public const ID = 'sqlite-compatible-v1';
    public static function affinity(string $type): string { return Values::affinity($type); }
    public static function normalize(mixed $v): mixed { return Values::normalize($v); }
    public static function cast(mixed $v, string $type): mixed { return Values::cast($v,$type); }
    public static function truth(mixed $v): ?int { return Values::truth($v); }
    public static function fold(mixed $v, ?string $coll): mixed { return Values::fold($v,$coll); }
    public static function compareWith(mixed $a,mixed $b,?string $coll): int { return Values::compareWith($a,$b,$coll); }
    public static function compareAffinity(mixed $a,mixed $b,?string $aa,?string $ba): array {
        return Values::compareAffinity($a,$b,$aa,$ba);
    }
}
