<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

require_once __DIR__ . '/SemanticProfile.php';
require_once __DIR__ . '/FunctionRegistry.php';
require_once __DIR__ . '/SqlDate.php';
require_once __DIR__ . '/SqlPrintf.php';

// Closed AST interpreter. No eval(), generated PHP or arbitrary function dispatch.
final class Evaluator {
    private PosqlFunctions $legacy;

    // Bound amplification before allocating results. The binary row format
    // already limits individual stored values to 16 MiB.
    private const MAX_VALUE_BYTES = 16777216;
    private const MAX_CHARACTER_ARRAY_BYTES = 1048576;

    private static function checkSize(int $n): void {
        if ($n > self::MAX_VALUE_BYTES) throw new SqlError('SQL value byte limit');
    }

    private function concat(string $a, string $b): string {
        self::checkSize(strlen($a) + strlen($b));
        return $this->legacy->concat($a, $b);
    }

    private function replaceBounded(string $s, string $find, string $replacement): string {
        if ($find !== '' && strlen($replacement) > strlen($find))
            self::checkSize(strlen($s) + substr_count($s, $find) * (strlen($replacement) - strlen($find)));
        return $this->legacy->replace($s, $find, $replacement);
    }

    private int $subqueryComparisons = 0;
    public const AGGREGATES = FunctionRegistry::AGGREGATES;

    // Hooks installed by Connection for the statement being run: correlated subqueries and
    // connection state (last_insert_rowid, changes).
    public static ?\Closure $subquery = null;
    public static ?\Closure $context = null;

    // min() and max() with several arguments are scalar functions.
    public static function isAggregate(array $e): bool {
        return $e[0] === 'call'
            && in_array($e[1], self::AGGREGATES, true)
            && (!in_array($e[1], ['min', 'max'], true) || count($e[2]) === 1);
    }

    public function __construct(
        private array $params,
        private array $affinities = [],
        private ?string $table = null,
        private bool $excluded = false,
        private array $collations = []
    ) {
        $this->legacy = new PosqlFunctions();
    }

    // The collating sequence a comparison of $a with $b uses; null is BINARY. An explicit COLLATE
    // wins, the left operand first, then a column's own collation, again the left operand first.
    // True when the expression is a column or carries COLLATE: SQLite then stops looking for a collation.
    public function decidesCollation(array $x): bool {
        while ($x[0] === 'cast') $x = $x[1]; // a CAST keeps the collating sequence of its operand
        if (in_array($x[0], ['col', 'qualified'], true)) {
            $c = $this->column($x);
            return $c !== null && ($this->collations[$c] ?? null) !== false;
        }
        return ($x[0] === 'resolved' && isset($x[3])) || $this->nestedCollation($x) !== false;
    }

    // The COLLATE found inside an expression the way sqlite3ExprCollSeq() looks for it: down the left
    // operand first, then the right one or the arguments. false when there is none, null for BINARY.
    private function nestedCollation(array $x): string | false | null {
        switch ($x[0]) {
            case 'collate':
                return $x[2] === 'BINARY' ? null : $x[2];
            case 'cast':
                return $this->nestedCollation($x[1]);
            case 'unary':
                return $this->nestedCollation($x[2]);
            case 'binary':
                $kids = [$x[2], $x[3]];
                break;
            case 'call':
                $kids = $x[2];
                break;
            case 'between':
                // SQLite does not propagate COLLATE from the bounds of BETWEEN to the node itself ...
                $kids = [$x[1]];
                break;
            case 'in':
                // ... but it does from the items of an IN list.
                $kids = array_merge([$x[1]], $x[2]);
                break;
            case 'case':
                $kids = $x[1] === null ? [] : [$x[1]];
                foreach ($x[2] as [$when, $then]) array_push($kids, $when, $then);
                if ($x[3] !== null) $kids[] = $x[3];
                break;
            default:
                return false;
        }
        foreach ($kids as $kid) {
            $c = $this->nestedCollation($kid);
            if ($c !== false) return $c;
        }
        return false;
    }

    public function collationOf(array $a, ?array $b = null): ?string {
        // As in SQLite, neither CAST nor a unary + hides the column, and so its collating sequence.
        while ($a[0] === 'cast' || ($a[0] === 'unary' && $a[1] === '+')) $a = $a[0] === 'cast' ? $a[1] : $a[2];
        while ($b !== null && ($b[0] === 'cast' || ($b[0] === 'unary' && $b[1] === '+'))) $b = $b[0] === 'cast' ? $b[1] : $b[2];
        foreach (array_filter([$a, $b]) as $x) {
            $c = $this->nestedCollation($x);
            if ($c !== false) return $c;
        }
        // A column decides, the left one first, even when its collation is the default BINARY.
        foreach (array_filter([$a, $b]) as $x) {
            // An outer column of a correlated subquery is still a column: its collating sequence counts.
            if ($x[0] === 'resolved' && isset($x[3])) return $x[3][1];
            $c = in_array($x[0], ['col', 'qualified'], true) ? $this->column($x) : null;
            if ($c === null || ($this->collations[$c] ?? null) === false) continue;
            return $this->collations[$c] ?? null;
        }
        return null;
    }

    public function column(array $e): ?string {
        if ($e[0] === 'col') return $e[1];
        if ($e[0] === 'qualified') {
            if ($this->excluded && $e[1] === 'excluded') return 'excluded.' . $e[2];
            if ($e[1] !== $this->table) throw new SqlError('Unknown table: ' . $e[1]);
            return $e[2];
        }
        return null;
    }

    public function exprAffinity(array $e): ?string {
        try {
            return $this->affinity($e);
        } catch (SqlError) {
            return null;
        }
    }

    private function affinity(array $e): ?string {
        if ($e[0] === 'cast') return SemanticProfile::affinity($e[2]);
        if ($e[0] === 'resolved') return $e[2];
        if ($e[0] === 'collate') return $this->affinity($e[1]);
        if ($e[0] === 'csub') return $e[1] === 'scalar' ? ($e[6] ?? null) : null;
        $c = $this->column($e);
        return $c === null ? null : ($this->affinities[$c] ?? null);
    }

    public function validate(array $e, bool $aggregate = false): void {
        switch ($e[0]) {
            case 'col':
            case 'qualified':
                $c = $this->column($e);
                if (!array_key_exists($c, $this->affinities)) throw new SqlError('Unknown column: ' . $c);
                break;
            case 'call':
                $name = $e[1];
                $n = count($e[2]);
                if ($aggregate && self::isAggregate($e)) {
                    if ($n < 1 || $n > ($name === 'group_concat' ? 2 : 1))
                        throw new SqlError('Aggregate requires one argument');
                    if (isset($e[3]) && $n !== 1) throw new SqlError('DISTINCT aggregates must have exactly one argument');
                    if ($e[2][0][0] === 'star') {
                        if ($name !== 'count') throw new SqlError('Only count(*) supported');
                        return;
                    }
                } else {
                    if (isset($e[3])) throw new SqlError('DISTINCT is only allowed inside an aggregate function');
                    if (self::isAggregate($e) || (!isset(FunctionRegistry::SCALARS[$name]) && in_array($name, self::AGGREGATES, true)))
                        throw new SqlError('Aggregate function not allowed here: ' . $name);
                    [$min, $max] = FunctionRegistry::SCALARS[$name] ?? throw new SqlError('Unsupported function: ' . $name);
                    if ($n < $min || $n > $max) throw new SqlError('Wrong number of function arguments');
                }
                foreach ($e[2] as $a) $this->validate($a);
                break;
            case 'case':
                if ($e[1] !== null) $this->validate($e[1]);
                foreach ($e[2] as [$when, $then]) {
                    $this->validate($when);
                    $this->validate($then);
                }
                if ($e[3] !== null) $this->validate($e[3]);
                break;
            case 'unary':
                $this->validate($e[2]);
                break;
            case 'cast':
                $this->validate($e[1]);
                break;
            case 'binary':
                $this->validate($e[2]);
                $this->validate($e[3]);
                break;
            case 'in':
            case 'inselect':
                $this->validate($e[1]);
                foreach ($e[2] as $a) $this->validate($a);
                break;
            case 'between':
                $this->validate($e[1]);
                $this->validate($e[2]);
                $this->validate($e[3]);
                break;
            case 'collate':
                $this->validate($e[1]);
                break;
            case 'escape':
                $this->validate($e[2]);
                $this->validate($e[3]);
                $this->validate($e[4]);
                break;
            case 'csub':
                foreach ($e[3] as $ref) $this->validate($ref);
                if ($e[1] === 'in') $this->validate($e[4]);
                break;
            case 'lit':
            case 'literal':
            case 'param':
            case 'bool':
            case 'resolved':
                break;
            default:
                throw new SqlError('Unsupported expression');
        }
    }

    public function constant(array $e): bool {
        try {
            (new self($this->params))->validate($e);
            return true;
        } catch (SqlError) {
            return false;
        }
    }

    /**
     * Same result as value(), with the per-node decisions that do not depend on the row (affinities, collation,
     * constants) made once. Nodes it does not specialise run through value().
     */
    public function compile(array $e): \Closure {
        $generic = fn (array $row): mixed => $this->value($e, $row);
        try {
            switch ($e[0]) {
                case 'lit':
                case 'bool':
                case 'resolved':
                    $v = SemanticProfile::normalize($e[1]);
                    return static fn (array $row): mixed => $v;
                case 'literal':
                    $v = SemanticProfile::normalize(Values::literal($e[1], $e[2]));
                    return static fn (array $row): mixed => $v;
                case 'param':
                    $params = $this->params;
                    $at = $e[1];
                    return static fn (array $row): mixed => SemanticProfile::normalize($params[$at]);
                case 'col':
                case 'qualified':
                    $name = $this->column($e);
                    return static fn (array $row): mixed => SemanticProfile::normalize($row[$name] ?? null);
                case 'binary':
                    $op = $e[1];
                    $left = $this->compile($e[2]);
                    $right = $this->compile($e[3]);
                    if (in_array($op, ['IS', 'IS NOT'], true) && $e[3][0] === 'bool') {
                        $want = $e[3][1];
                        $is = $op === 'IS';
                        return static fn (array $row): mixed => SemanticProfile::normalize(
                            (int) ((SemanticProfile::truth($left($row)) === $want) === $is)
                        );
                    }
                    if (in_array($op, ['IS', 'IS NOT', '=', '==', '!=', '<>', '<', '>', '<=', '>='], true)) {
                        $aa = $this->affinity($e[2]);
                        $ba = $this->affinity($e[3]);
                        $coll = $this->collationOf($e[2], $e[3]);
                        return fn (array $row): mixed => SemanticProfile::normalize(
                            $this->comparison($op, $left($row), $right($row), $aa, $ba, $coll)
                        );
                    }
                    if ($op === 'AND' || $op === 'OR') {
                        $and = $op === 'AND';
                        return static function (array $row) use ($left, $right, $and): mixed {
                            $x = SemanticProfile::truth($left($row));
                            $y = SemanticProfile::truth($right($row));
                            return SemanticProfile::normalize($and
                                ? (($x === 0 || $y === 0) ? 0 : (($x === null || $y === null) ? null : 1))
                                : (($x === 1 || $y === 1) ? 1 : (($x === null || $y === null) ? null : 0)));
                        };
                    }
                    return $generic;
                default:
                    return $generic;
            }
        } catch (SqlError) {
            return $generic;
        }
    }

    public function value(array $e, array $row = []): mixed {
        return SemanticProfile::normalize(match ($e[0]) {
            'lit',
            'bool',
            'resolved' => $e[1],
            'cast' => SemanticProfile::cast($this->value($e[1], $row), $e[2]),
            'literal' => Values::literal($e[1], $e[2]),
            'param' => $this->params[$e[1]],
            'col',
            'qualified' => $row[$this->column($e)] ?? null,
            'unary' => $this->unary($e[1], $this->value($e[2], $row)),
            'binary' => $this->binaryExpr($e, $row),
            'in',
            'inselect' => $this->in($e, $row),
            'between' => $this->between($e, $row),
            'collate' => $this->value($e[1], $row),
            'escape' => $this->likeEscape($e, $row),
            'csub' => $this->correlated($e, $row),
            'case' => $this->choose($e, $row),
            'call' => $this->call($e[1], $e[2], $row),
            default => throw new SqlError('Unsupported expression')
        });
    }

    // Branches are evaluated lazily, like SQLite.
    private function choose(array $e, array $row): mixed {
        [, $base, $arms, $else] = $e;
        $x = $base === null ? null : $this->value($base, $row);
        foreach ($arms as [$when, $then]) {
            $hit = $base === null
                ? SemanticProfile::truth($this->value($when, $row))
                : $this->comparison(
                    '=',
                    $x,
                    $this->value($when, $row),
                    $this->affinity($base),
                    $this->affinity($when),
                    $this->collationOf($base, $when)
                );
            if ($hit === 1) return $this->value($then, $row);
        }
        return $else === null ? null : $this->value($else, $row);
    }

    private function binaryExpr(array $e, array $row): mixed {
        $a = $this->value($e[2], $row);
        if (in_array($e[1], ['IS', 'IS NOT'], true) && $e[3][0] === 'bool')
            return (int) ((SemanticProfile::truth($a) === $e[3][1]) === ($e[1] === 'IS'));
        return $this->binary(
            $e[1],
            $a,
            $this->value($e[3], $row),
            $this->affinity($e[2]),
            $this->affinity($e[3]),
            $this->collationOf($e[2], $e[3])
        );
    }

    private function unary(string $op, mixed $v): mixed {
        if ($v === null) return null;
        return match ($op) {
            'NOT' => 1 - SemanticProfile::truth($v),
            '+' => $v,
            '-' => -Values::number($v, true),
            '~' => ~$this->intCast($v),
            default => throw new SqlError('Unsupported unary operator')
        };
    }

    private function intCast(mixed $v): int {
        return SemanticProfile::cast($v, 'INTEGER');
    }

    private function comparison(string $op, mixed $a, mixed $b, ?string $aa, ?string $ba, ?string $coll = null): ?int {
        [$a, $b] = SemanticProfile::compareAffinity($a, $b, $aa, $ba);
        if ($op === 'IS' || $op === 'IS NOT') {
            return (int) ((SemanticProfile::compareWith($a, $b, $coll) === 0) === ($op === 'IS'));
        }
        if ($a === null || $b === null) return null;
        $c = SemanticProfile::compareWith($a, $b, $coll);
        return (int) match ($op) {
            '=',
            '==' => $c === 0,
            '!=',
            '<>' => $c !== 0,
            '<' => $c < 0,
            '>' => $c > 0,
            '<=' => $c <= 0,
            '>=' => $c >= 0
        };
    }

    private function binary(
        string $op,
        mixed $a,
        mixed $b,
        ?string $aa = null,
        ?string $ba = null,
        ?string $coll = null
    ): mixed {
        if (in_array($op, ['IS', 'IS NOT', '=', '==', '!=', '<>', '<', '>', '<=', '>='], true))
            return $this->comparison($op, $a, $b, $aa, $ba, $coll);
        if ($op === 'AND' || $op === 'OR') {
            $x = SemanticProfile::truth($a);
            $y = SemanticProfile::truth($b);
            return $op === 'AND'
                ? (($x === 0 || $y === 0) ? 0 : (($x === null || $y === null) ? null : 1))
                : (($x === 1 || $y === 1) ? 1 : (($x === null || $y === null) ? null : 0));
        }
        if ($a === null || $b === null) return null;
        if ($op === '||') return $this->concat(Values::text($a), Values::text($b));
        if ($op === 'LIKE' || $op === 'NOT LIKE') {
            return (int) ($this->like(Values::text($a), Values::text($b)) === ($op === 'LIKE'));
        }
        if ($op === 'GLOB' || $op === 'NOT GLOB') {
            return (int) ($this->glob(Values::text($a), Values::text($b)) === ($op === 'GLOB'));
        }
        $x = Values::number($a, true);
        $y = Values::number($b, true);
        return match ($op) {
            '+' => $x + $y,
            '-' => $x - $y,
            '*' => $x * $y,
            '/' => $y == 0
                ? null
                : (is_int($x) && is_int($y) && !($x === PHP_INT_MIN && $y === -1) ? intdiv($x, $y) : $x / $y),
            '%' => ($iy = $this->intCast($b)) === 0
                ? null
                : (is_float($x) || is_float($y) ? (float) ($this->intCast($a) % $iy) : $this->intCast($a) % $iy),
            '&' => $this->intCast($a) & $this->intCast($b),
            '|' => $this->intCast($a) | $this->intCast($b),
            '<<',
            '>>' => $this->shift($this->intCast($a), $this->intCast($b), $op === '<<'),
            default => throw new SqlError('Unsupported operator: ' . $op)
        };
    }

    // SQLite-style ASCII case folding and wildcard matching. Limit pathological
    // patterns rather than allowing unrestricted recursive regex backtracking.
    private function like(string $text, string $pattern, ?string $escape = null): bool {
        $text = explode("\0", strtolower($text), 2)[0];
        $pattern = explode("\0", strtolower($pattern), 2)[0];
        if (strlen($pattern) > 50000 || strlen($text) > 1048576) throw new SqlError('LIKE input too large');
        $tokens = [];
        $p = $this->characters($pattern);
        for ($i = 0; $i < count($p); $i++) {
            $c = $p[$i];
            if ($escape !== null && $c === $escape) {
                if ($i + 1 >= count($p)) return false;
                $tokens[] = ['c', $p[++$i]];
            } elseif ($c === '%') $tokens[] = ['*'];
            elseif ($c === '_') $tokens[] = ['?'];
            else $tokens[] = ['c', $c];
        }
        return $this->matchTokens($this->characters($text), $tokens);
    }

    // GLOB is case sensitive and has * ? and [set] with ranges and [^set].
    private function glob(string $text, string $pattern): bool {
        $text = explode("\0", $text, 2)[0];
        $pattern = explode("\0", $pattern, 2)[0];
        if (strlen($pattern) > 50000 || strlen($text) > 1048576) throw new SqlError('GLOB input too large');
        $p = $this->characters($pattern);
        $tokens = [];
        for ($i = 0; $i < count($p); $i++) {
            $c = $p[$i];
            if ($c === '*') $tokens[] = ['*'];
            elseif ($c === '?') $tokens[] = ['?'];
            elseif ($c === '[') {
                $j = $i + 1;
                $invert = ($p[$j] ?? '') === '^';
                if ($invert) $j++;
                $set = [];
                $first = true;
                while ($j < count($p) && ($p[$j] !== ']' || $first)) {
                    $first = false;
                    if (($p[$j + 1] ?? '') === '-' && isset($p[$j + 2]) && $p[$j + 2] !== ']') {
                        $set[] = [$p[$j], $p[$j + 2]];
                        $j += 3;
                    } else $set[] = [$p[$j], $p[$j++]];
                }
                if ($j >= count($p)) return false;
                $tokens[] = ['[', $set, $invert];
                $i = $j;
            } else $tokens[] = ['c', $c];
        }
        return $this->matchTokens($this->characters($text), $tokens);
    }

    private function matchTokens(array $s, array $p): bool {
        $n = count($s);
        $m = count($p);
        $i = 0;
        $j = 0;
        $star = -1;
        $mark = 0;
        $steps = 0;
        while ($i < $n) {
            if (++$steps > 10000000) throw new SqlError('LIKE work limit exceeded');
            if ($j < $m && $p[$j][0] !== '*' && $this->tokenMatches($p[$j], $s[$i])) {
                $i++;
                $j++;
                continue;
            }
            if ($j < $m && $p[$j][0] === '*') {
                $star = $j++;
                $mark = $i;
                continue;
            }
            if ($star < 0) return false;
            $j = $star + 1;
            $i = ++$mark;
        }
        while ($j < $m && $p[$j][0] === '*') $j++;
        return $j === $m;
    }

    private function tokenMatches(array $token, string $c): bool {
        if ($token[0] === '?') return true;
        if ($token[0] === 'c') return $token[1] === $c;
        $hit = false;
        foreach ($token[1] as [$lo, $hi]) $hit = $hit || ($c >= $lo && $c <= $hi);
        return $hit !== $token[2];
    }

    private function likeEscape(array $e, array $row): ?int {
        [, $op, $x, $y, $esc, $neg] = $e;
        $a = $this->value($x, $row);
        $b = $this->value($y, $row);
        $c = $this->value($esc, $row);
        if ($a === null || $b === null || $c === null) return null;
        $char = Values::text($c);
        if (count($this->characters($char)) !== 1) throw new SqlError('ESCAPE expression must be a single character');
        $r = $op === 'GLOB'
            ? $this->glob(Values::text($a), Values::text($b))
            : $this->like(Values::text($a), Values::text($b), strtolower($char));
        return (int) ($r !== $neg);
    }

    private function shift(int $x, int $n, bool $left): int {
        if ($n < 0) {
            $left = !$left;
            $n = $n === PHP_INT_MIN ? 64 : -$n;
        }
        if ($n >= 64) return !$left && $x < 0 ? -1 : 0;
        return $left ? $x << $n : $x >> $n;
    }

    private function in(array $e, array $row): ?int {
        if (isset($e[6])) return $this->quantified($e, $row);
        if (!$e[2]) return $e[3] ? 1 : 0;
        $x = $this->value($e[1], $row);
        $unknown = false;
        // SQLite rewrites x IN (y) as x = +y when y is a constant: y's COLLATE counts, its affinity does not.
        // A list with a single non-constant element is an ordinary IN list.
        $single = $e[0] === 'in' && count($e[2]) === 1 && $this->constant($e[2][0]);
        // x IN (SELECT y ...) compares like x = y: the left side decides the collation, else the column of y does.
        $coll = $this->collationOf($e[1]);
        if ($e[0] === 'inselect' && !$this->decidesCollation($e[1])) $coll = $e[4] ?? null;
        $set = $this->membership($e, $coll);
        if ($set !== null) {
            if ($x === null) return null;
            if (isset($set['keys'][self::memberKey($x, $coll)])) return $e[3] ? 0 : 1;
            return $set['null'] ? null : ($e[3] ? 1 : 0);
        }
        foreach ($e[2] as $a) {
            if ($e[0] === 'inselect' && ++$this->subqueryComparisons > 10000000)
                throw new SqlError('IN subquery work limit');
            $r = $this->comparison(
                '=',
                $x,
                $this->value($a, $row),
                $this->affinity($e[1]),
                $e[0] === 'inselect' ? $this->affinity($a) : null,
                $single ? $this->collationOf($e[1], $a) : $coll
            );
            if ($r === 1) return $e[3] ? 0 : 1;
            if ($r === null) $unknown = true;
        }
        return $unknown ? null : ($e[3] ? 1 : 0);
    }

    // x op ALL|ANY (SELECT ...): ALL is true on an empty set, ANY false; an unknown comparison matters only when
    // no other one decides.
    private function quantified(array $e, array $row): ?int {
        [$op, $all] = $e[6];
        if (!$e[2]) return $all ? 1 : 0;
        $x = $this->value($e[1], $row);
        $coll = $this->decidesCollation($e[1]) ? $this->collationOf($e[1]) : ($e[4] ?? null);
        $unknown = false;
        foreach ($e[2] as $a) {
            if (++$this->subqueryComparisons > 10000000) throw new SqlError('IN subquery work limit');
            $r = $this->comparison($op, $x, $this->value($a, $row), $this->affinity($e[1]), $this->affinity($a), $coll);
            if ($r === null) $unknown = true;
            elseif ($r === ($all ? 0 : 1)) return $r;
        }
        return $unknown ? null : ($all ? 1 : 0);
    }

    // A long list of values from an uncorrelated subquery is looked up in a hash instead of compared one by one.
    // That is the same answer only when no affinity is applied to either side, which holds when both have the
    // same one (or both a numeric one); otherwise null and the caller compares each value.
    private array $memberSets = [];

    private function membership(array $e, ?string $coll): ?array {
        if ($e[0] !== 'inselect' || !isset($e[5]) || count($e[2]) < 16) return null;
        $left = $this->affinity($e[1]);
        $right = $e[2][0][2] ?? null;
        $numeric = ['INTEGER', 'REAL', 'NUMERIC'];
        if (!($left === $right || (in_array($left, $numeric, true) && in_array($right, $numeric, true)))) return null;
        $id = $e[5] . '|' . ($coll ?? '');
        if (!isset($this->memberSets[$id])) {
            $set = ['keys' => [], 'null' => false];
            foreach ($e[2] as $item) {
                if ($item[1] === null) $set['null'] = true;
                else $set['keys'][self::memberKey($item[1], $coll)] = true;
            }
            $this->memberSets[$id] = $set;
        }
        return $this->memberSets[$id];
    }

    // Values that compare equal give the same key: 1 and 1.0, and text equal under the collation.
    private static function memberKey(mixed $v, ?string $coll): string {
        if (is_int($v)) return 'n' . $v;
        if (is_float($v)) return is_finite($v) && floor($v) === $v && abs($v) < 9.2e18 ? 'n' . (int) $v : 'f' . $v;
        if ($v instanceof Blob) return 'b' . $v->bytes;
        return 's' . SemanticProfile::fold($v, $coll);
    }

    private function between(array $e, array $row): ?int {
        $x = $this->value($e[1], $row);
        $a = $this->comparison(
            '>=',
            $x,
            $this->value($e[2], $row),
            $this->affinity($e[1]),
            $this->affinity($e[2]),
            $this->collationOf($e[1], $e[2])
        );
        $b = $this->comparison(
            '<=',
            $x,
            $this->value($e[3], $row),
            $this->affinity($e[1]),
            $this->affinity($e[3]),
            $this->collationOf($e[1], $e[3])
        );
        $r = $this->binary('AND', $a, $b);
        return $r === null ? null : ($e[4] ? 1 - $r : $r);
    }

    /** UTF-8 bytes of a code point; surrogates become U+FFFD. Written here so that mbstring is not needed. */
    private static function utf8(int $cp): string {
        if ($cp >= 0xd800 && $cp <= 0xdfff) $cp = 0xfffd;
        if ($cp < 0x80) return chr($cp);
        if ($cp < 0x800) return chr(0xc0 | $cp >> 6) . chr(0x80 | $cp & 0x3f);
        if ($cp < 0x10000) return chr(0xe0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 0x3f) . chr(0x80 | $cp & 0x3f);
        return chr(0xf0 | $cp >> 18) . chr(0x80 | $cp >> 12 & 0x3f) . chr(0x80 | $cp >> 6 & 0x3f) . chr(0x80 | $cp & 0x3f);
    }
    /** Code point of the first character of a nonempty text; the first byte when the text is not UTF-8. */
    private static function codepoint(string $s): int {
        if (preg_match('/\A./us', $s, $m) !== 1) return ord($s[0]);
        $c = $m[0];
        $n = strlen($c);
        $cp = ord($c[0]) & [1 => 0x7f, 0x1f, 0x0f, 0x07][$n];
        for ($i = 1; $i < $n; $i++) $cp = $cp << 6 | ord($c[$i]) & 0x3f;
        return $cp;
    }
    private function characters(string $text): array {
        if (strlen($text) > self::MAX_CHARACTER_ARRAY_BYTES) throw new SqlError('SQL character work limit');
        if (preg_match_all('/./us', $text, $m) === false) throw new SqlError('Invalid UTF-8 text');
        return $m[0];
    }

    private function call(string $n, array $args, array $row): mixed {
        if ($n === 'coalesce' || $n === 'ifnull') {
            // SQLite evaluates these lazily. Use the actual historical methods.
            $values = [];
            foreach ($args as $e) {
                $values[] = $v = $this->value($e, $row);
                if ($v !== null) break;
            }
            return $n === 'coalesce'
                ? $this->legacy->coalesce(...$values)
                : $this->legacy->ifnull($values[0], $values[1] ?? null);
        }
        if ($n === 'iif') {
            return SemanticProfile::truth($this->value($args[0], $row)) === 1
                ? $this->value($args[1], $row)
                : $this->value($args[2], $row);
        }
        $a = array_map(fn ($e) => $this->value($e, $row), $args);
        $v = $a[0] ?? null;
        $special = $this->special($n, $a, $args);
        if ($special !== false) return $special;
        if ($n === 'typeof') return Values::type($v);
        if ($n === 'nullif') {
            // The collation of the first argument that has one, like the NEEDCOLL functions of SQLite.
            // A plain column counts even when its collation is BINARY.
            $coll = $this->decidesCollation($args[0]) ? $this->collationOf($args[0]) : $this->collationOf($args[1]);
            return $this->comparison('=', $v, $a[1], null, null, $coll) === 1 ? null : $v;
        }
        if ($n === 'hex') {
            $text = Values::text($v) ?? '';
            self::checkSize(2 * strlen($text));
            return strtoupper(bin2hex($text));
        }
        if (in_array(null, $a, true)) return null;
        $t = Values::text($v);
        return match ($n) {
            'length' => $v instanceof Blob ? strlen($v->bytes) : count($this->characters(explode("\0", $t, 2)[0])),
            'lower' => strtolower($t),
            'upper' => strtoupper($t),
            'abs' => $this->absolute($v),
            'round' => SqlPrintf::round((float) Values::number($v, true), $this->int32($a[1] ?? 0)),
            'replace' => $this->replaceBounded($t, Values::text($a[1]), Values::text($a[2])),
            'trim',
            'ltrim',
            'rtrim' => $this->trimText($t, Values::text($a[1] ?? ' '), $n),
            'substr',
            'substring' => $this->substring($v, $a),
            default => throw new SqlError('Unsupported function: ' . $n)
        };
    }

    // Functions with their own NULL handling. false means "not one of these".
    private function special(string $n, array $a, array $args): mixed {
        switch ($n) {
            case 'min':
            case 'max':
                if (in_array(null, $a, true)) return null;
                $coll = null;
                foreach ($args as $x) $coll ??= $this->collationOf($x);
                // As in minmaxFunc(): with equal arguments min() returns the later one, max() the earlier one.
                $best = $a[0];
                foreach (array_slice($a, 1) as $x) {
                    $c = SemanticProfile::compareWith($best, $x, $coll);
                    if (($n === 'min' && $c >= 0) || ($n === 'max' && $c < 0)) $best = $x;
                }
                return $best;
            case 'replace':
                // The checks run in the order of replaceFunc(): an empty pattern wins over a NULL replacement.
                if ($a[0] === null || $a[1] === null) return null;
                if (Values::text($a[1]) === '') return $a[0];
                if ($a[2] === null) return null;
                return $this->replaceBounded(Values::text($a[0]), Values::text($a[1]), Values::text($a[2]));
            case 'printf':
            case 'format':
                if (($a[0] ?? null) === null) return null;
                return SqlPrintf::format(Values::text($a[0]), array_slice($a, 1));
            case 'quote':
                return SqlPrintf::quote($a[0]);
            case 'char':
                $out = '';
                foreach ($a as $x) {
                    $cp = $x === null ? 0 : $this->intCast($x);
                    if ($cp < 0 || $cp > 0x10ffff) $cp = 0xfffd;
                    $out .= self::utf8($cp);
                }
                self::checkSize(strlen($out));
                return $out;
            case 'unicode':
                if ($a[0] === null) return null;
                $s = Values::text($a[0]);
                return $s === '' ? null : self::codepoint($s);
            case 'zeroblob':
                if ($a[0] === null) return null;
                $len = max(0, $this->intCast($a[0]));
                self::checkSize($len);
                return new Blob(str_repeat("\0", $len));
            case 'randomblob':
                if ($a[0] === null) return null;
                $len = max(1, $this->intCast($a[0]));
                self::checkSize($len);
                return new Blob(random_bytes($len));
            case 'random':
                return random_int(PHP_INT_MIN, PHP_INT_MAX);
            case 'last_insert_rowid':
            case 'changes':
            case 'total_changes':
                return self::$context === null ? 0 : (self::$context)($n);
            case 'sqlite_version':
                return '3.40.1';
            case 'likely':
            case 'unlikely':
                return $a[0];
            case 'likelihood':
                return $a[0];
            case 'concat':
                // Not in SQLite 3.40.1: as in SQLite 3.44 and later, NULL arguments count as empty text.
                $out = '';
                foreach ($a as $x) {
                    if ($x !== null) $out .= Values::text($x);
                    self::checkSize(strlen($out));
                }
                return $out;
            case 'instr':
                if ($a[0] === null || $a[1] === null) return null;
                $blobs = $a[0] instanceof Blob && $a[1] instanceof Blob;
                $hay = Values::text($a[0]);
                $need = Values::text($a[1]);
                if ($need === '') return 1;
                $at = strpos($hay, $need);
                if ($at === false) return 0;
                return $blobs ? $at + 1 : $at - preg_match_all('/[\x80-\xBF]/', substr($hay, 0, $at)) + 1;
            case 'glob':
                if ($a[0] === null || $a[1] === null) return null;
                return (int) $this->glob(Values::text($a[1]), Values::text($a[0]));
            case 'like':
                if ($a[0] === null || $a[1] === null || ($a[2] ?? 0) === null) return null;
                $esc = isset($a[2]) ? Values::text($a[2]) : null;
                if ($esc !== null && count($this->characters($esc)) !== 1)
                    throw new SqlError('ESCAPE expression must be a single character');
                return (int) $this->like(Values::text($a[1]), Values::text($a[0]), $esc === null ? null : strtolower($esc));
            case 'date':
                return SqlDate::date($a);
            case 'time':
                return SqlDate::time($a);
            case 'datetime':
                return SqlDate::datetime($a);
            case 'julianday':
                return SqlDate::julianday($a);
            case 'unixepoch':
                return SqlDate::unixepoch($a);
            case 'current_timestamp':
                return SqlDate::datetime([]);
            case 'current_date':
                return SqlDate::date([]);
            case 'current_time':
                return SqlDate::time([]);
            case 'strftime':
                return $a[0] === null ? null : SqlDate::strftime(Values::text($a[0]), array_slice($a, 1));
        }
        if (in_array($n, self::MATH, true)) return $this->math($n, $a);
        return false;
    }

    private const MATH = [
        'sign', 'ceil', 'ceiling', 'floor', 'trunc', 'sqrt', 'exp', 'ln', 'log', 'log10', 'log2', 'pow', 'power', 'mod',
        'pi', 'sin', 'cos', 'tan', 'asin', 'acos', 'atan', 'atan2', 'sinh', 'cosh', 'tanh', 'degrees', 'radians'
    ];

    // The math functions of SQLite's SQLITE_ENABLE_MATH_FUNCTIONS build; a non-numeric argument or a
    // domain error gives NULL.
    private function math(string $n, array $a): int | float | null {
        if ($n === 'pi') return M_PI;
        foreach ($a as $x) if ($x === null) return null;
        $nums = [];
        foreach ($a as $x) {
            // sqlite3_value_numeric_type(): text counts only when all of it is a number; a blob never does.
            if ($x instanceof Blob || (is_string($x) && Values::number($x) === null)) return null;
            $nums[] = Values::number($x);
        }
        $x = (float) $nums[0];
        $r = match ($n) {
            'sign' => $nums[0] > 0 ? 1 : ($nums[0] < 0 ? -1 : 0),
            'ceil',
            'ceiling' => is_int($nums[0]) ? $nums[0] : ceil($x),
            'floor' => is_int($nums[0]) ? $nums[0] : floor($x),
            'trunc' => is_int($nums[0]) ? $nums[0] : ($x < 0 ? ceil($x) : floor($x)),
            'sqrt' => $x < 0 ? null : sqrt($x),
            'exp' => exp($x),
            'ln' => $x <= 0 ? null : log($x),
            'log10' => $x <= 0 ? null : log10($x),
            'log2' => $x <= 0 ? null : log($x, 2),
            'log' => isset($nums[1])
                ? ($x <= 0 || $nums[1] <= 0 || $x == 1.0 ? null : log((float) $nums[1]) / log($x))
                : ($x <= 0 ? null : log10($x)),
            'pow',
            'power' => is_nan($p = (float) ($x ** (float) $nums[1])) ? null : $p,
            'mod' => (float) $nums[1] == 0.0 ? null : fmod($x, (float) $nums[1]),
            'sin' => sin($x),
            'cos' => cos($x),
            'tan' => tan($x),
            'asin' => $x < -1 || $x > 1 ? null : asin($x),
            'acos' => $x < -1 || $x > 1 ? null : acos($x),
            'atan' => atan($x),
            'atan2' => atan2($x, (float) $nums[1]),
            'sinh' => sinh($x),
            'cosh' => cosh($x),
            'tanh' => tanh($x),
            'degrees' => rad2deg($x),
            'radians' => deg2rad($x)
        };
        return is_float($r) && (is_nan($r) || is_infinite($r)) ? null : $r;
    }

    // A correlated subquery: the hook runs the query once per distinct set of outer values.
    private function correlated(array $e, array $row): mixed {
        $values = [];
        $affinities = [];
        $collations = [];
        foreach ($e[3] as $ref) {
            $values[] = $this->value($ref, $row);
            $affinities[] = $this->affinity($ref);
            $collations[] = $this->decidesCollation($ref) ? [true, $this->collationOf($ref)] : null;
        }
        if (self::$subquery === null) throw new SqlError('Unsupported subquery here');
        [$kind, $result, $aff, $coll] = (self::$subquery)($e, $values, $affinities, $collations) + [3 => null];
        if ($kind === 'in') {
            $list = array_map(static fn ($v) => ['resolved', $v, $aff], $result);
            $node = ['inselect', $e[4], $list, $e[5], $coll];
            if (isset($e[8])) array_push($node, null, $e[8]);
            return $this->in($node, $row);
        }
        return $result;
    }

    private function absolute(mixed $v): int | float {
        if (is_string($v) || $v instanceof Blob) return abs((float) Values::number($v, true));
        if ($v === PHP_INT_MIN) throw new SqlError('Integer overflow');
        return abs($v);
    }

    private function trimText(string $s, string $chars, string $n): string {
        $set = array_fill_keys($this->characters($chars), true);
        $a = $this->characters($s);
        $l = 0;
        $r = count($a);
        if ($n !== 'rtrim') while ($l < $r && isset($set[$a[$l]])) $l++;
        if ($n !== 'ltrim') while ($r > $l && isset($set[$a[$r - 1]])) $r--;
        return implode('', array_slice($a, $l, $r - $l));
    }

    // Port of SQLite 3.40.1 src/func.c substrFunc (public domain).
    // SQLite 3.40.1 reads both position arguments as signed 32-bit integers.
    private function int32(mixed $v): int {
        $n = $this->intCast($v) & 0xffffffff;
        return $n >= 0x80000000 ? $n - 0x100000000 : $n;
    }

    private function substring(mixed $v, array $a): mixed {
        $blob = $v instanceof Blob;
        $chars = $blob ? null : $this->characters(explode("\0", Values::text($v), 2)[0]);
        $len = $blob ? strlen($v->bytes) : count($chars);
        $p1 = $this->int32($a[1]);
        $p2 = isset($a[2]) ? $this->int32($a[2]) : 1000000000;
        $negative = false;
        if ($p2 < 0) {
            $p2 = -$p2;
            $negative = true;
        }
        if ($p1 < 0) {
            $p1 += $len;
            if ($p1 < 0) {
                $p2 = max(0, $p2 + $p1);
                $p1 = 0;
            }
        } elseif ($p1 > 0) $p1--;
        elseif ($p2 > 0) $p2--;
        if ($negative) {
            $p1 -= $p2;
            if ($p1 < 0) {
                $p2 += $p1;
                $p1 = 0;
            }
        }
        $start = min($len, $p1);
        $length = max(0, min($p2, $len - $p1));
        return $blob ? new Blob(substr($v->bytes, $start, $length)) : implode('', array_slice($chars, $start, $length));
    }
}

// Legacy PHP type names; native declarations above are authoritative.
