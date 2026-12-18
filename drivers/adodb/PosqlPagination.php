<?php

namespace GrugletDB\Adodb;

// Posql PEAR/DB/posql.php, DB_posql::modifyLimitQuery(), original method body.
// Copyright (c) 2010 Polygon Planet; MIT option (licenses/Posql-MIT.txt).
// Callers restrict integer arguments to +/- 2^31-1 so %.0f cannot lose precision.
final class PosqlPagination {
    public static function modifyLimitQuery($query, $from, $count) {
        $result = sprintf('%s LIMIT %.0f OFFSET %.0f', $query, $count, $from);
        return $result;
    }
}
