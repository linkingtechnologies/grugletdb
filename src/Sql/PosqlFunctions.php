<?php

namespace GrugletDB\Sql;

// Extracted from Posql src/method.php, revision 4c0961a96ec05a56d5d60d1a7e3d72571ed41abf.
// Copyright (c) 2008-2019 Polygon Planet. MIT option; see licenses/Posql-MIT.txt.
// Three original method bodies retained verbatim; replace adapted for SQLite.
final class PosqlFunctions {
    function coalesce() {
        $result = null;
        $argn = func_num_args();
        if ($argn) {
            $args = func_get_args();
            while (--$argn >= 0) {
                $arg = array_shift($args);
                if ($arg !== null) {
                    $result = $arg;
                    break;
                }
            }
        }
        return $result;
    }

    function ifnull($expr1 = null, $expr2 = null) {
        $args = func_get_args();
        $result = call_user_func_array(array($this, 'coalesce'), $args);
        return $result;
    }

    function concat() {
        $result = null;
        $argn = func_num_args();
        if ($argn) {
            $args = func_get_args();
            $result = '';
            while (--$argn >= 0) {
                $val = array_shift($args);
                if ($val === null) {
                    $result = null;
                    break;
                }
                $result .= (string) $val;
            }
        }
        return $result;
    }

    // Adapted from Posql method.php replace(): enforce SQLite NULL behavior.
    function replace($string = null, $search = null, $replace = null) {
        if ($string === null || $search === null || $replace === null) return null;
        if ($search !== '') {
            $string = str_replace($search, $replace, $string);
        }
        return $string;
    }
}

// Legacy PHP type names; native declarations above are authoritative.
