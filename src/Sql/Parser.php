<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

require_once __DIR__ . '/Lexer.php';
require_once __DIR__ . '/../Instant.php';

// The precedence table and precedence-climbing algorithm are translated from
// rqlite/sql token.go Precedence and parser.go parseBinaryExpr (MIT, Ben Johnson).
// Revision 5c0832fea6e181e88826f212bff8107fa0a6947e. Statement parser and compact
// array AST are new GrugletDB code, not a port of the full Go grammar.
final class Parser {
    private string $spelled = '';
    private Lexer $lexer;
    private array $t;
    private int $slot = 0;
    private array $named = [], $used = [];
    private int $depth = 0;
    private int $tokens = 0;
    private int $lastEnd = 0;
    private int $subqueries = 0;
    // FOR SYSTEM_TIME AS OF clauses by their text, the plain tables read without one, and the CTE names.
    private array $asof = [], $plain = [], $ctes = [];
    private const NO_AS_OF = ['sqlite_master', 'sqlite_schema', 'sqlite_temp_master', 'sqlite_temp_schema', 'sqlite_sequence'];
    private const NOT_AN_ALIAS = [
        'FROM', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'OFFSET', 'UNION', 'INTERSECT', 'EXCEPT', 'ON', 'AND',
        'OR', 'NOT', 'IS', 'IN', 'BETWEEN', 'LIKE', 'ISNULL', 'NOTNULL', 'COLLATE', 'GLOB', 'REGEXP', 'MATCH', 'ESCAPE',
        'WINDOW', 'OVER', 'FILTER', 'NULLS', 'RETURNING', 'AS'
    ];
    private const UNSUPPORTED = [
        'RETURNING', 'REGEXP', 'MATCH', 'WINDOW', 'OVER', 'FILTER', 'NULLS', 'RIGHT', 'FULL', 'NATURAL', 'USING'
    ];
    private const PREC = [
        'OR' => 1,
        'AND' => 2,
        '=' => 4,
        '==' => 4,
        '!=' => 4,
        '<>' => 4,
        'IS' => 4,
        'IN' => 4,
        'BETWEEN' => 4,
        'LIKE' => 4,
        'GLOB' => 4,
        'ISNULL' => 4,
        'NOTNULL' => 4,
        'NOT' => 4,
        '<' => 5,
        '>' => 5,
        '<=' => 5,
        '>=' => 5,
        '&' => 7,
        '|' => 7,
        '<<' => 7,
        '>>' => 7,
        '+' => 8,
        '-' => 8,
        '*' => 9,
        '/' => 9,
        '%' => 9,
        '||' => 10
    ];

    public function __construct(private string $sql, private bool $quantified = false, private bool $timeTravel = true) {
        if (strlen($sql) > 1048576 || str_contains($sql, "\0")) throw new SqlError('Invalid SQL length or NUL');
        $this->lexer = new Lexer($sql);
        $this->t = $this->lexer->scan();
    }

    private function take(): array {
        if (++$this->tokens > 32768) throw new SqlError('SQL token budget exceeded');
        $t = $this->t;
        $this->lastEnd = $t[3] ?? 0;
        $this->t = $this->lexer->scan();
        return $t;
    }

    private function token(): string {
        return in_array($this->t[0], ['word', 'op'], true) ? strtoupper($this->t[1]) : '';
    }

    private function at(string $s): bool {
        return $this->token() === $s;
    }

    private function eat(string $s): bool {
        if (!$this->at($s)) return false;
        $this->take();
        return true;
    }

    private function need(string $s): void {
        if (!$this->eat($s)) throw new SqlError('Expected ' . $s . '; got ' . $this->t[1]);
    }

    private function name(): string {
        if (!in_array($this->t[0], ['word', 'ident'], true)) throw new SqlError('Expected identifier');
        $n = $this->take()[1];
        if ($n === '' || str_contains($n, "\0")) throw new SqlError('Invalid identifier');
        $this->spelled = $n;
        return strtolower($n);
    }

    // Names match without regard to case, but result columns keep the spelling that was written.
    private function spelledList(): array {
        $this->need('(');
        $names = $this->list(function () {
            $this->name();
            return $this->spelled;
        });
        $this->need(')');
        return $names;
    }

    private function list(callable $f): array {
        $a = [];
        do {
            $a[] = $f();
        } while ($this->eat(','));
        return $a;
    }

    private function nameList(): array {
        $this->need('(');
        $names = $this->list(fn () => $this->name());
        $this->need(')');
        return $names;
    }

    private function param(string $s): int {
        if ($s === '?') $i = ++$this->slot;
        elseif ($s[0] === '?') {
            $i = (int) substr($s, 1);
            $this->slot = max($i, $this->slot);
        } else {
            $i = $this->named[$s] ??= ++$this->slot;
        }
        if ($i < 1 || $i > 32766) throw new SqlError('Parameter index out of range');
        $this->used[$i] = true;
        return $i;
    }

    // COLLATE is a postfix operator that binds tighter than any prefix or infix operator.
    private function operand(): array {
        $x = $this->primary();
        while ($this->eat('COLLATE')) $x = ['collate', $x, strtoupper($this->name())];
        return $x;
    }

    // A parenthesised or EXISTS query: SELECT, VALUES or WITH ... SELECT.
    private function subselect(): array {
        if (++$this->subqueries > 256) throw new SqlError('Subquery limit');
        if ($this->eat('WITH')) return $this->withSelect();
        if ($this->eat('VALUES')) return $this->selectBody(true);
        $this->need('SELECT');
        return $this->selectBody();
    }

    private function primary(): array {
        $op = $this->token();
        if (in_array($op, ['+', '-', '~', 'NOT'], true)) {
            $this->take();
            // SQLite treats the signed minimum decimal literal as an integer.
            if ($op === '-' && $this->t[0] === 'int' && $this->t[1] === '9223372036854775808') {
                $this->take();
                return ['lit', PHP_INT_MIN];
            }
            return ['unary', $op, $this->expr($op === 'NOT' ? 3 : 11)];
        }
        if ($this->eat('CAST')) {
            $this->need('(');
            $e = $this->expr();
            $this->need('AS');
            $type = '';
            while (in_array($this->t[0], ['word', 'ident'], true))
                $type .= ($type === '' ? '' : ' ') . strtoupper($this->take()[1]);
            if ($type === '') throw new SqlError('Expected CAST type');
            if ($this->eat('(')) {
                $this->literalSize();
                if ($this->eat(',')) $this->literalSize();
                $this->need(')');
            }
            $this->need(')');
            return ['cast', $e, $type];
        }
        if ($this->eat('CASE')) return $this->caseExpression();
        // rqlite/sql parseExists and parseOperand: nested SELECT dispatch, adapted to array AST.
        if ($this->eat('EXISTS')) {
            $this->need('(');
            $q = $this->subselect();
            $this->need(')');
            return ['subquery', 'exists', $q];
        }
        if ($this->eat('(')) {
            if ($this->at('SELECT') || $this->at('WITH') || $this->at('VALUES')) {
                $q = $this->subselect();
                $this->need(')');
                return ['subquery', 'scalar', $q];
            }
            $e = $this->expr();
            if ($this->at(',')) {
                $items = [$e];
                while ($this->eat(',')) $items[] = $this->expr();
                $this->need(')');
                return ['row', $items];
            }
            $this->need(')');
            return $e;
        }
        if ($this->eat('NULL')) return ['lit', null];
        foreach (['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME'] as $keyword)
            if ($this->eat($keyword)) return ['call', strtolower($keyword), []];
        if ($this->eat('TRUE')) return ['bool', 1];
        if ($this->eat('FALSE')) return ['bool', 0];
        [$kind, $v] = $this->t;
        if (in_array($kind, ['int', 'real', 'text', 'blob'], true)) {
            $this->take();
            return ['literal', $kind, $v];
        }
        if ($kind === 'bind') {
            $this->take();
            return ['param', $this->param($v)];
        }
        $name = $this->name();
        if ($this->eat('(')) {
            $args = [];
            if ($this->eat('*')) {
                $args = [['star']];
                $this->need(')');
            } elseif ($this->eat(')')) {
                // count() is count(*).
                if ($name === 'count') $args = [['star']];
            } else {
                $distinct = $this->eat('DISTINCT');
                $args = $this->list(fn () => $this->expr());
                $this->need(')');
                if ($distinct) return $this->filtered(['call', $name, $args, true]);
            }
            return $this->filtered(['call', $name, $args]);
        }
        if ($this->eat('.')) return $this->eat('*') ? ['qstar', $name] : ['qualified', $name, $this->name()];
        return ['col', $name];
    }

    // agg(x) FILTER (WHERE c) is agg(CASE WHEN c THEN x END): an aggregate skips the NULLs that the CASE gives to the
    // rows that fail the condition, and count(*) counts the 1 given to the others.
    private function filtered(array $call): array {
        if (!$this->at('FILTER')) return $call;
        $this->take();
        $this->need('(');
        $this->need('WHERE');
        $when = $this->expr();
        $this->need(')');
        $name = $call[1];
        if (!in_array($name, Evaluator::AGGREGATES, true) || (in_array($name, ['min', 'max'], true) && count($call[2]) !== 1))
            throw new SqlError('FILTER may not be used with non-aggregate ' . $name . '()');
        $value = $call[2][0][0] === 'star' ? ['literal', 'int', '1'] : $call[2][0];
        $call[2][0] = ['case', null, [[$when, $value]], null];
        return $call;
    }

    // ['case', base or null, [[when, then], ...], else or null]
    private function caseExpression(): array {
        $base = $this->at('WHEN') ? null : $this->expr();
        $arms = [];
        $this->need('WHEN');
        do {
            $when = $this->expr();
            $this->need('THEN');
            $arms[] = [$when, $this->expr()];
        } while ($this->eat('WHEN'));
        $else = $this->eat('ELSE') ? $this->expr() : null;
        $this->need('END');
        return ['case', $base, $arms, $else];
    }

    private function expr(int $min = 1): array {
        if (++$this->depth > 100) throw new SqlError('Expression nesting limit');
        try {
            $x = $this->operand();
            $chain = 0;
            while (($p = self::PREC[$this->token()] ?? 0) >= $min) {
                if (++$chain > 100) throw new SqlError('Expression operator limit');
                $op = $this->take()[1];
                $op = strtoupper($op);
                $neg = false;
                if ($op === 'ISNULL' || $op === 'NOTNULL') {
                    $x = ['binary', $op === 'ISNULL' ? 'IS' : 'IS NOT', $x, ['lit', null]];
                    continue;
                }
                if ($op === 'NOT') {
                    $neg = true;
                    $op = $this->token();
                    if ($op === 'NULL') {
                        $this->take();
                        $x = ['binary', 'IS NOT', $x, ['lit', null]];
                        continue;
                    }
                    if (!in_array($op, ['IN', 'BETWEEN', 'LIKE', 'GLOB'], true))
                        throw new SqlError('Unsupported NOT operator');
                    $this->take();
                }
                if ($op === 'IS') {
                    if ($this->eat('NOT')) $op = $this->eat('DISTINCT') ? $this->needFrom('IS') : 'IS NOT';
                    elseif ($this->eat('DISTINCT')) $op = $this->needFrom('IS NOT');
                }
                if ($op === 'IN') {
                    $this->need('(');
                    if ($this->at('SELECT') || $this->at('WITH') || $this->at('VALUES')) {
                        $q = $this->subselect();
                        $this->need(')');
                        $x = $x[0] === 'row' ? $this->rowIn($x[1], $q, $neg) : ['inquery', $x, $q, $neg];
                        continue;
                    }
                    $ys = $this->eat(')') ? [] : $this->list(fn () => $this->expr());
                    if ($ys) $this->need(')');
                    if ($x[0] === 'row') {
                        // An OR of the comparisons; an empty list is false.
                        $any = null;
                        foreach ($ys as $y) {
                            $eq = $this->rowCompare('=', $x, $y);
                            $any = $any === null ? $eq : ['binary', 'OR', $any, $eq];
                        }
                        $any ??= ['bool', 0];
                        $x = $neg ? ['unary', 'NOT', $any] : $any;
                        continue;
                    }
                    $x = ['in', $x, $ys, $neg];
                    continue;
                }
                if ($op === 'BETWEEN') {
                    $a = $this->expr($p + 1);
                    $this->need('AND');
                    $b = $this->expr($p + 1);
                    if ($x[0] === 'row') {
                        $both = ['binary', 'AND', $this->rowCompare('>=', $x, $a), $this->rowCompare('<=', $x, $b)];
                        $x = $neg ? ['unary', 'NOT', $both] : $both;
                        continue;
                    }
                    $x = ['between', $x, $a, $b, $neg];
                    continue;
                }
                if (
                    $this->quantified && in_array($op, ['=', '==', '<>', '!=', '<', '>', '<=', '>='], true)
                        && in_array($this->token(), ['ALL', 'ANY', 'SOME'], true)
                ) {
                    if ($x[0] === 'row') throw new SqlError('Unsupported quantified row comparison');
                    $all = strtoupper($this->take()[1]) === 'ALL';
                    $this->need('(');
                    if (!$this->at('SELECT') && !$this->at('WITH') && !$this->at('VALUES'))
                        throw new SqlError('Quantified comparison needs a subquery');
                    $q = $this->subselect();
                    $this->need(')');
                    $cmp = $op === '==' ? '=' : ($op === '!=' ? '<>' : $op);
                    $x = ['inquery', $x, $q, false, [$cmp, $all]];
                    continue;
                }
                $y = $this->expr($p + 1);
                if (($op === 'LIKE' || $op === 'GLOB') && $this->eat('ESCAPE')) {
                    $x = ['escape', $op, $x, $y, $this->expr($p + 1), $neg];
                    continue;
                }
                if ($x[0] === 'row' || $y[0] === 'row') {
                    $x = $this->rowCompare($neg ? 'NOT ' . $op : $op, $x, $y);
                    continue;
                }
                $x = ['binary', $neg ? 'NOT ' . $op : $op, $x, $y];
            }
            return $x;
        } finally {
            $this->depth--;
        }
    }

    // Row values are rewritten into plain expressions, with the NULL logic that SQLite documents for them.
    private function rowCompare(string $op, array $a, array $b): array {
        if ($a[0] !== 'row' || $b[0] !== 'row' || count($a[1]) !== count($b[1]))
            throw new SqlError('Row value misused');
        [$l, $r] = [$a[1], $b[1]];
        $n = count($l);
        $join = function (string $each, string $glue) use ($l, $r, $n): array {
            $x = ['binary', $each, $l[0], $r[0]];
            for ($i = 1; $i < $n; $i++) $x = ['binary', $glue, $x, ['binary', $each, $l[$i], $r[$i]]];
            return $x;
        };
        switch ($op) {
            case '=':
            case '==':
                return $join('=', 'AND');
            case '<>':
            case '!=':
                return $join('<>', 'OR');
            case 'IS':
                return $join('IS', 'AND');
            case 'IS NOT':
                return $join('IS NOT', 'OR');
            case '<':
            case '<=':
            case '>':
            case '>=':
                $strict = $op[0];
                $x = ['binary', $op, $l[$n - 1], $r[$n - 1]];
                for ($i = $n - 2; $i >= 0; $i--)
                    $x = ['binary', 'OR', ['binary', $strict, $l[$i], $r[$i]], ['binary', 'AND', ['binary', '=', $l[$i], $r[$i]], $x]];
                return $x;
        }
        throw new SqlError('Row value misused');
    }

    // (a, b) IN (SELECT x, y ...): true when a row matches, else NULL when a comparison was unknown, else false.
    private function rowIn(array $left, array $query, bool $neg): array {
        $n = count($left);
        $names = [];
        $match = null;
        foreach ($left as $i => $item) {
            $names[] = '__c' . $i;
            $eq = ['binary', '=', $item, ['col', '__c' . $i]];
            $match = $match === null ? $eq : ['binary', 'AND', $match, $eq];
        }
        $outer = (new self('WITH __r(' . implode(', ', $names) . ') AS (SELECT 1) SELECT CASE WHEN sum(__m IS 1) > 0 THEN 1 '
            . 'WHEN sum(__m IS NULL) > 0 THEN NULL ELSE 0 END FROM (SELECT 0 AS __m FROM __r)'))->parse();
        $outer['source']['query']['cols'][0][0] = $match;
        $outer['with'][0][2] = $query;
        $x = ['subquery', 'scalar', $outer];
        return $neg ? ['unary', 'NOT', $x] : $x;
    }

    private function needFrom(string $op): string {
        $this->need('FROM');
        return $op;
    }

    private function column(): array {
        $label = $this->t[1];
        $name = $this->name();
        $type = '';
        $typeFrom = $this->t[2];
        while (
            in_array($this->t[0], ['word', 'ident'], true)
                && !in_array(
                    $this->token(),
                    [
                        'PRIMARY', 'NOT', 'NULL', 'DEFAULT', 'UNIQUE', 'CHECK', 'REFERENCES', 'COLLATE', 'GENERATED',
                        'CONSTRAINT', 'AUTOINCREMENT'
                    ],
                    true
                )
        ) {
            $type .= ($type === '' ? '' : ' ') . strtoupper($this->take()[1]);
        }
        if ($this->eat('(')) {
            $this->literalSize();
            if ($this->eat(',')) $this->literalSize();
            $this->need(')');
            $type .= '(...)';
        }
        $typeText = $type === '' ? '' : trim(substr($this->sql, $typeFrom, $this->lastEnd - $typeFrom));
        // SQLite reports the six standard one-word types in capitals whatever way they were written.
        if (in_array(strtoupper(trim($typeText, '"`[]\'')), ['ANY', 'BLOB', 'INT', 'INTEGER', 'REAL', 'TEXT'], true)) {
            $typeText = strtoupper(trim($typeText, '"`[]\''));
        }
        $pk = false;
        $auto = false;
        $nn = false;
        $unique = false;
        $primary = false;
        $default = ['lit', null];
        $checks = [];
        $checkText = [];
        $foreign = [];
        $collate = null;
        $defaultText = null;
        $constraint = null;
        while (true) {
            if ($this->eat('CONSTRAINT')) {
                $this->name();
                $constraint = $this->spelled;
                continue;
            }
            if ($this->at('CHECK')) {
                [$checks[], $checkText[]] = $this->checkConstraint($constraint);
                $constraint = null;
                continue;
            }
            $constraint = null;
            if ($this->eat('PRIMARY')) {
                $this->need('KEY');
                if (!$this->eat('ASC')) $this->eat('DESC');
                if ($pk || $primary) throw new SqlError('Multiple primary keys');
                // Only INTEGER PRIMARY KEY aliases the ROWID. As in SQLite, any other
                // type keeps a ROWID table and gets a unique index.
                if ($type === 'INTEGER') {
                    $pk = true;
                    $auto = $this->eat('AUTOINCREMENT');
                } else {
                    $primary = true;
                    if ($this->at('AUTOINCREMENT')) throw new SqlError('AUTOINCREMENT requires INTEGER PRIMARY KEY');
                }
            } elseif ($this->eat('NOT')) {
                $this->need('NULL');
                $nn = true;
            } elseif ($this->eat('UNIQUE')) {
                $unique = true;
            } elseif ($this->eat('COLLATE')) {
                $collate = strtoupper($this->name());
            } elseif ($this->at('NULL')) {
                $this->take();
            } elseif ($this->at('REFERENCES')) $foreign[] = $this->foreignConstraint($name);
            elseif ($this->eat('DEFAULT')) {
                // A literal, a signed literal, CURRENT_TIMESTAMP/DATE/TIME or a parenthesised constant expression.
                if ($this->eat('(')) {
                    $from = $this->t[2];
                    $default = $this->expr();
                    $defaultText = substr($this->sql, $from, $this->lastEnd - $from);
                    $this->need(')');
                } else {
                    $from = $this->t[2];
                    $default = $this->operand();
                    $defaultText = substr($this->sql, $from, $this->lastEnd - $from);
                }
                if (!in_array($default[0], ['lit', 'literal', 'unary', 'bool', 'call', 'binary', 'case', 'cast'], true))
                    throw new SqlError('Only literal defaults supported');
            } else break;
        }
        return [
            'name' => $name,
            'label' => $label,
            'type' => $type,
            'typeText' => $typeText,
            'pk' => $pk,
            'autoincrement' => $auto,
            'notnull' => $nn,
            'unique' => $unique,
            'primary' => $primary,
            'default' => $default,
            'defaultText' => $defaultText,
            'checks' => $checks,
            'checkText' => $checkText,
            'foreign' => $foreign,
            'collate' => $collate
        ];
    }

    // Selective translations of rqlite/sql parseCheckConstraint,
    // parseForeignKeyConstraint and parseUpsertClause (MIT, Ben Johnson).
    // The expression, and what a violation is reported as: the constraint name, or the expression as written.
    private function checkConstraint(?string $name): array {
        $this->need('CHECK');
        $from = $this->t[2] + 1;
        $this->need('(');
        $e = $this->expr();
        $to = $this->t[2];
        $this->need(')');
        return [$e, $name ?? trim(substr($this->sql, $from, $to - $from))];
    }

    private function foreignConstraint(?string $column = null): array {
        if ($column === null) {
            $this->need('FOREIGN');
            $this->need('KEY');
            $this->need('(');
            $column = $this->name();
            $this->need(')');
        }
        $this->need('REFERENCES');
        $table = $this->name();
        $label = $this->spelled;
        $parent = $parentLabel = null;
        if ($this->eat('(')) {
            $parent = $this->name();
            $parentLabel = $this->spelled;
            $this->need(')');
        }
        // Selective continuation of rqlite/sql parseForeignKeyConstraint: ON event action.
        $actions = [];
        while ($this->eat('ON')) {
            $event = $this->token();
            if (!in_array($event, ['DELETE', 'UPDATE'], true) || isset($actions[$event]))
                throw new SqlError('Unsupported foreign key action');
            $this->take();
            if ($this->eat('NO')) {
                $this->need('ACTION');
                $action = 'NO ACTION';
            } elseif ($this->eat('CASCADE')) $action = 'CASCADE';
            elseif ($this->eat('SET')) {
                $this->need('NULL');
                $action = 'SET NULL';
            } else throw new SqlError('Unsupported foreign key action');
            $actions[$event] = $action;
        }
        return compact('column', 'table', 'parent', 'actions', 'label', 'parentLabel');
    }

    private function upsertClause(): array {
        $this->need('ON');
        $this->need('CONFLICT');
        $target = null;
        if ($this->eat('(')) {
            $target = $this->list(fn () => $this->name());
            $this->need(')');
        }
        $this->need('DO');
        if ($this->eat('NOTHING')) return ['target' => $target, 'sets' => [], 'where' => null];
        $this->need('UPDATE');
        $this->need('SET');
        $sets = $this->list(function () {
            $n = $this->name();
            $this->need('=');
            return [$n, $this->expr()];
        });
        $where = $this->eat('WHERE') ? $this->expr() : null;
        return compact('target', 'sets', 'where');
    }

    // A PRAGMA argument: number, quoted or bare word. Returns a PHP int, float or string.
    private function pragmaValue(): int | float | string {
        $sign = $this->eat('-') ? -1 : ($this->eat('+') ? 1 : 1);
        [$kind, $v] = $this->t;
        if (!in_array($kind, ['int', 'real', 'text', 'ident', 'word'], true)) throw new SqlError('Invalid PRAGMA value');
        $this->take();
        if ($kind === 'int') return $sign * Values::literal('int', $v);
        if ($kind === 'real') return $sign * (float) $v;
        return $kind === 'word' ? strtolower($v) : $v;
    }

    private function literalSize(): void {
        if ($this->take()[0] !== 'int') throw new SqlError('Expected a numeric type size, for example VARCHAR(100)');
    }

    private function nextIsWord(string $word): bool {
        $next = (clone $this->lexer)->scan();
        return $next[0] === 'word' && strtoupper($next[1]) === $word;
    }

    // FOR SYSTEM_TIME AS OF TIMESTAMP '<ISO 8601 with zone>' | SNAPSHOT '<manifest id>' | CHECKPOINT '<name>'
    private function asOf(): array {
        if (!$this->timeTravel) throw new SqlError('FOR SYSTEM_TIME AS OF is not supported by this SQL dialect');
        $this->take();
        $this->need('SYSTEM_TIME');
        $this->need('AS');
        $this->need('OF');
        $kind = $this->token();
        if (!in_array($kind, ['TIMESTAMP', 'SNAPSHOT', 'CHECKPOINT'], true))
            throw new SqlError('Expected TIMESTAMP, SNAPSHOT or CHECKPOINT after FOR SYSTEM_TIME AS OF');
        $this->take();
        if ($this->t[0] !== 'text') throw new SqlError('Expected a quoted string after FOR SYSTEM_TIME AS OF ' . $kind);
        $value = $this->take()[1];
        if ($kind === 'TIMESTAMP') {
            $value = \GrugletDB\Instant::parse($value)
                ?? throw new SqlError('Invalid TIMESTAMP in FOR SYSTEM_TIME AS OF: expected ISO 8601 with a time zone, for example 2026-12-20T10:00:00Z');
        } elseif ($kind === 'SNAPSHOT') {
            $value = strtolower($value);
            if (!preg_match('/\A[0-9a-f]{64}\z/D', $value)) throw new SqlError('Invalid SNAPSHOT in FOR SYSTEM_TIME AS OF: expected a 64 digit hexadecimal manifest id');
        } elseif (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $value)) {
            throw new SqlError('Invalid CHECKPOINT name in FOR SYSTEM_TIME AS OF');
        }
        return ['kind' => strtolower($kind), 'value' => $value];
    }

    // Selective port of rqlite/sql parseSource, parseJoinOperator and
    // parseJoinConstraint (MIT). Only named tables and INNER/LEFT/CROSS ON.
    private function source(): array {
        $query = null;
        $call = null;
        if ($this->eat('(')) {
            $query = $this->subselect();
            $this->need(')');
            $table = '(subquery ' . ++$this->subqueries . ')';
        } else {
            $table = $this->name();
            if ($this->eat('.')) $table = $this->name();
            if ($this->at('(')) {
                $this->take();
                $args = $this->at(')') ? [] : $this->list(fn () => $this->expr());
                $this->need(')');
                $call = [$table, $args];
                $table = '(' . $table . ' ' . ++$this->subqueries . ')';
            }
        }
        if ($this->at('FOR') && $this->nextIsWord('SYSTEM_TIME')) {
            if ($query !== null || $call !== null) throw new SqlError('FOR SYSTEM_TIME AS OF applies to tables and views only');
            $asof = $this->asOf();
            $this->asof[json_encode($asof)] = $asof;
        } elseif ($query === null && $call === null && !in_array($table, self::NO_AS_OF, true) && !str_starts_with($table, 'pragma_')) {
            $this->plain[$table] = true;
        }
        $alias = $this->eat('AS') ? $this->name() : null;
        if (
            $alias === null
                && in_array($this->t[0], ['word', 'ident'], true)
                && !in_array(
                    $this->token(),
                    [
                        'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS',
                        'NATURAL', 'OUTER', 'ON', 'USING', 'UNION', 'INTERSECT', 'EXCEPT', 'WINDOW', 'INDEXED', 'NOT',
                        'RETURNING'
                    ],
                    true
                )
        )
            $alias = $this->name();
        $source = ['table' => $table, 'alias' => $alias ?? $table];
        if ($query !== null) $source['query'] = $query;
        if ($call !== null) $source['call'] = $call;
        return $source;
    }

    private function joins(): array {
        $joins = [];
        while (in_array($this->token(), $this->quantified ? ['JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'CROSS', ',', 'NATURAL'] : ['JOIN', 'INNER', 'LEFT', 'CROSS', ','], true)) {
            $kind = 'inner';
            $natural = false;
            // NATURAL and USING are resolved against the table columns when the SELECT runs; only the dialect
            // frontend (flag on) produces them.
            if ($this->token() === 'NATURAL') {
                $this->take();
                $natural = true;
            }
            if (!$natural && $this->eat(',')) {
                $source = $this->source();
                $joins[] = $source + ['kind' => 'cross', 'on' => null, 'comma' => true];
                if (count($joins) > 63 || (count($joins) > 8 && array_filter($joins, fn ($j) => !($j['comma'] ?? false))))
                    throw new SqlError('JOIN limit');
                continue;
            }
            if ($this->eat('LEFT')) {
                $kind = 'left';
                $this->eat('OUTER');
            } elseif ($this->quantified && ($this->at('RIGHT') || $this->at('FULL'))) {
                $kind = strtolower($this->take()[1]);
                $this->eat('OUTER');
            } elseif ($this->eat('CROSS')) {
                if ($natural) throw new SqlError('NATURAL CROSS JOIN is not valid');
                $kind = 'cross';
            } else $this->eat('INNER');
            $this->need('JOIN');
            $source = $this->source();
            $extra = [];
            if ($natural) $extra['natural'] = true;
            elseif ($this->quantified && $this->eat('USING')) {
                if ($kind === 'cross') throw new SqlError('CROSS JOIN cannot have USING');
                $this->need('(');
                $names = $this->list(fn () => $this->name());
                $this->need(')');
                if (count(array_unique(array_map('strtolower', $names))) !== count($names))
                    throw new SqlError('Duplicate column in USING');
                $extra['using'] = $names;
            }

            $on = $extra || !$this->eat('ON') ? null : $this->expr();
            $joins[] = $source + ['kind' => $kind, 'on' => $on] + $extra;
            if (count($joins) > 8) throw new SqlError('JOIN limit');
        }
        return $joins;
    }

    // An alias may follow its expression with or without AS. Words that continue the
    // statement, or name an operator this grammar lacks, are never taken as aliases.
    private function columnAlias(): ?string {
        $as = $this->eat('AS');
        // As in SQLite, a string literal in this position names the column, and the name may be empty.
        if (($this->t[0] === 'text' || $this->t[0] === 'ident') && $this->t[1] === '') {
            $this->take();
            return $this->spelled = '';
        }
        if ($this->t[0] === 'text') {
            $this->t[0] = 'ident';
            return $this->name();
        }
        if ($as) return $this->name();
        if ($this->t[0] === 'ident') return $this->name();
        if ($this->t[0] !== 'word' || in_array($this->token(), self::NOT_AN_ALIAS, true)) return null;
        return $this->name();
    }

    // Original GrugletDB SELECT parser factored for nested SELECT operands.
    private function selectCore(): array {
        $distinct = $this->eat('DISTINCT');
        if (!$distinct) $this->eat('ALL');
        $cols = $this->list(function () {
            $start = $this->t[2];
            $e = $this->eat('*') ? ['star'] : $this->expr();
            $text = $e[0] === 'star' ? '' : trim(substr($this->sql, $start, $this->lastEnd - $start));
            $alias = $this->columnAlias();
            return [$e, $alias, $text, $alias === null ? null : $this->spelled];
        });
        $source = $this->eat('FROM') ? $this->source() : null;
        $table = $source['table'] ?? null;
        $joins = $source === null ? [] : $this->joins();
        $where = $this->eat('WHERE') ? $this->expr() : null;
        $group = [];
        if ($this->eat('GROUP')) {
            $this->need('BY');
            $group = $this->list(fn () => $this->expr());
        }
        $having = $this->eat('HAVING') ? $this->expr() : null;
        return compact('table', 'source', 'joins', 'group', 'having', 'cols', 'where', 'distinct');
    }

    // VALUES (...), (...) rows; each row becomes a SELECT without FROM, as in SQLite.
    private function valuesRows(): array {
        return $this->list(function () {
            $this->need('(');
            $row = $this->list(fn () => $this->expr());
            $this->need(')');
            return $row;
        });
    }

    private function valuesCore(array $row): array {
        $cols = [];
        foreach ($row as $i => $e) $cols[] = [$e, 'column' . ($i + 1), '', null];
        return [
            'table' => null,
            'source' => null,
            'joins' => [],
            'group' => [],
            'having' => null,
            'cols' => $cols,
            'where' => null,
            'distinct' => false
        ];
    }

    private function branch(): array {
        return [
            'order' => [],
            'limit' => null,
            'offset' => null,
            'compound' => [],
            'with' => [],
            'op' => 'select'
        ];
    }

    // ORDER BY and LIMIT after the last compound branch apply to the whole compound.
    // Compound entries are [all, query, operator]; SQLite gives UNION, INTERSECT and EXCEPT equal precedence.
    private function selectBody(bool $values = false): array {
        $compound = [];
        if ($values) {
            $rows = $this->valuesRows();
            $core = $this->valuesCore($rows[0]);
            foreach (array_slice($rows, 1) as $row) {
                if (count($row) !== count($rows[0]))
                    throw new SqlError('All VALUES must have the same number of terms');
                $compound[] = [true, $this->valuesCore($row) + $this->branch(), 'union'];
            }
        } else $core = $this->selectCore();
        while (in_array($this->token(), ['UNION', 'INTERSECT', 'EXCEPT'], true)) {
            $kind = strtolower($this->take()[1]);
            $all = $kind === 'union' && $this->eat('ALL');
            // UNION CORRESPONDING [BY (columns)]: only the dialect frontend (flag on) produces it.
            $by = null;
            if ($this->quantified && $this->eat('CORRESPONDING')) {
                $by = [];
                if ($this->eat('BY')) {
                    $this->need('(');
                    $by = $this->list(fn () => $this->name());
                    $this->need(')');
                }
            }
            if ($this->eat('VALUES')) {
                $rows = $this->valuesRows();
                if (count($rows) !== 1) throw new SqlError('A compound VALUES branch must have one row');
                $branch = $this->valuesCore($rows[0]);
            } else {
                $this->need('SELECT');
                $branch = $this->selectCore();
            }
            $entry = [$all, $branch + $this->branch(), $kind];
            if ($by !== null) $entry[] = $by;
            $compound[] = $entry;
            if (count($compound) > 63) throw new SqlError('Compound SELECT limit exceeded');
        }
        $order = [];
        if ($this->eat('ORDER')) {
            $this->need('BY');
            $order = $this->list(function () {
                $e = $this->expr();
                $dir = $this->eat('DESC') ? -1 : 1;
                if ($dir === 1) $this->eat('ASC');
                return [$e, $dir];
            });
        }
        $limit = null;
        $offset = null;
        if ($this->eat('LIMIT')) {
            $limit = $this->expr();
            if ($this->eat('OFFSET')) $offset = $this->expr();
            elseif ($this->eat(',')) {
                $offset = $limit;
                $limit = $this->expr();
            }
        }
        return $core + compact('order', 'limit', 'offset', 'compound') + ['with' => [], 'op' => 'select'];
    }

    // Common table expressions, after the WITH keyword. A table that reads itself is evaluated recursively.
    private function withSelect(): array {
        [$recursive, $with] = $this->withClause();
        if ($this->eat('VALUES')) $s = $this->selectBody(true);
        elseif ($this->eat('SELECT')) $s = $this->selectBody();
        else throw new SqlError('WITH is only supported before SELECT, VALUES, INSERT, UPDATE or DELETE');
        $s['with'] = $with;
        $s['recursive'] = $recursive;
        return $s;
    }

    private function withClause(): array {
        $recursive = $this->eat('RECURSIVE');
        $with = $this->list(function () {
            $name = $this->name();
            $this->ctes[$name] = true;
            $columns = $this->at('(') ? $this->spelledList() : null;
            $this->need('AS');
            if ($this->eat('NOT')) $this->need('MATERIALIZED');
            else $this->eat('MATERIALIZED');
            $this->need('(');
            $query = $this->subselect();
            $this->need(')');
            return [$name, $columns, $query];
        });
        if (count($with) > 32) throw new SqlError('WITH limit exceeded');
        return [$recursive, $with];
    }

    public function parse(): array {
        $op = $this->token();
        $this->take();
        $with = null;
        while (true) {
        switch ($op) {
            case 'CREATE':
                $unique = $this->eat('UNIQUE');
                if (!$unique && $this->eat('VIEW')) {
                    $if = $this->eat('IF');
                    if ($if) {
                        $this->need('NOT');
                        $this->need('EXISTS');
                    }
                    $start = $this->t[2];
                    $name = $this->name();
                    $label = $this->spelled;
                    $cols = $this->at('(') ? $this->spelledList() : null;
                    $this->need('AS');
                    $bodyStart = $this->t[2];
                    $this->subselect();
                    $s = [
                        'op' => 'create_view',
                        'name' => $name,
                        'label' => $label,
                        'if' => $if,
                        'cols' => $cols,
                        'text' => substr($this->sql, $start, $this->lastEnd - $start),
                        'body' => substr($this->sql, $bodyStart, $this->lastEnd - $bodyStart)
                    ];
                    break;
                }
                if ($unique || $this->at('INDEX')) {
                    $this->need('INDEX');
                    $if = $this->eat('IF');
                    if ($if) {
                        $this->need('NOT');
                        $this->need('EXISTS');
                    }
                    $start = $this->t[2];
                    $index = $this->name();
                    $label = $this->spelled;
                    $this->need('ON');
                    $table = $this->name();
                    $this->need('(');
                    $cols = [];
                    $collations = [];
                    do {
                        $cols[] = $this->name();
                        $collations[] = $this->eat('COLLATE') ? strtoupper($this->name()) : null;
                        if (!$this->eat('ASC')) $this->eat('DESC');
                    } while ($this->eat(','));
                    $this->need(')');
                    $text = substr($this->sql, $start, $this->lastEnd - $start);
                    $s = compact('index', 'label', 'table', 'cols', 'collations', 'unique', 'if', 'text') + [
                        'op' => 'create_index'
                    ];
                    break;
                }
                $this->need('TABLE');
                $if = $this->eat('IF');
                if ($if) {
                    $this->need('NOT');
                    $this->need('EXISTS');
                }
                $start = $this->t[2];
                $table = $this->name();
                $label = $this->spelled;
                $nameText = substr($this->sql, $start, $this->lastEnd - $start);
                if ($this->eat('AS')) {
                    $text = $nameText;
                    $s = ['op' => 'create_as', 'table' => $table, 'label' => $label, 'if' => $if, 'text' => $text, 'query' => $this->subselect()];
                    break;
                }
                $this->need('(');
                $cols = [];
                $checks = [];
                $checkText = [];
                $foreign = [];
                $uniques = [];
                $primaryKey = null;
                do {
                    // A constraint name is kept for CHECK, which reports it, and otherwise ignored.
                    $constraint = null;
                    if ($this->eat('CONSTRAINT')) {
                        $this->name();
                        $constraint = $this->spelled;
                    }
                    if ($this->at('CHECK')) [$checks[], $checkText[]] = $this->checkConstraint($constraint);
                    elseif ($this->at('FOREIGN')) $foreign[] = $this->foreignConstraint();
                    elseif ($this->eat('UNIQUE')) $uniques[] = $this->nameList();
                    elseif ($this->eat('PRIMARY')) {
                        if ($primaryKey !== null) throw new SqlError('Multiple primary keys');
                        $this->need('KEY');
                        $primaryKey = $this->nameList();
                        $uniques[] = ['primary key'];
                    } else {
                        $cols[] = $this->column();
                    }
                } while ($this->eat(','));
                $this->need(')');
                // WITHOUT ROWID changes SQLite's storage, not its results; a primary key becomes mandatory and NOT NULL.
                // STRICT makes the column types binding (checked on every write).
                $without = false;
                $strict = false;
                if ($this->at('WITHOUT') || $this->at('STRICT')) {
                    do {
                        if (!$without && $this->eat('WITHOUT')) {
                            $this->need('ROWID');
                            $without = true;
                        } elseif (!$strict && $this->eat('STRICT')) $strict = true;
                        else throw new SqlError('Invalid table option');
                    } while ($this->eat(','));
                }
                $text = substr($this->sql, $start, $this->lastEnd - $start);
                if ($primaryKey !== null) {
                    foreach ($cols as $c) if ($c['pk'] || $c['primary']) throw new SqlError('Multiple primary keys');
                    $byName = array_column($cols, 'type', 'name');
                    foreach ($primaryKey as $n)
                        if (!isset($byName[$n])) throw new SqlError('Unknown primary key column: ' . $n);
                    // The primary key keeps its textual place among the UNIQUE constraints.
                    $at = array_search(['primary key'], $uniques, true);
                    if (count($primaryKey) === 1 && $byName[$primaryKey[0]] === 'INTEGER') {
                        foreach ($cols as &$c) if ($c['name'] === $primaryKey[0]) $c['pk'] = true;
                        unset($c);
                        array_splice($uniques, $at, 1);
                    } else $uniques[$at] = $primaryKey;
                }
                if (!$cols) throw new SqlError('Expected column');
                if ($without) {
                    $hasKey = $primaryKey !== null;
                    foreach ($cols as $c) $hasKey = $hasKey || $c['pk'] || $c['primary'];
                    if (!$hasKey) throw new SqlError('PRIMARY KEY missing on table ' . $table);
                    foreach ($cols as &$c)
                        if ($c['pk'] || $c['primary'] || in_array($c['name'], $primaryKey ?? [], true)) $c['notnull'] = true;
                    unset($c);
                }
                $s = [
                    'op' => 'create',
                    'table' => $table,
                    'label' => $label,
                    'cols' => $cols,
                    'if' => $if,
                    'checks' => $checks,
                    'checkText' => $checkText,
                    'foreign' => $foreign,
                    'uniques' => $uniques,
                    'primaryKey' => $primaryKey,
                    'strict' => $strict,
                    'text' => $text
                ];
                break;
            // ADD [COLUMN] branch selectively translated from rqlite/sql parseAlterTableStatement;
            // RENAME and DROP COLUMN follow the SQLite documentation.
            case 'ALTER':
                $this->need('TABLE');
                $table = $this->name();
                if ($this->eat('RENAME')) {
                    if ($this->eat('TO')) {
                        $to = $this->name();
                        $s = ['op' => 'alter_rename', 'table' => $table, 'to' => $to, 'label' => $this->spelled];
                        break;
                    }
                    $this->eat('COLUMN');
                    $from = $this->name();
                    $this->need('TO');
                    $to = $this->name();
                    $s = ['op' => 'alter_rename_column', 'table' => $table, 'from' => $from, 'to' => $to, 'label' => $this->spelled];
                    break;
                }
                if ($this->eat('DROP')) {
                    $this->eat('COLUMN');
                    $s = ['op' => 'alter_drop', 'table' => $table, 'column' => $this->name()];
                    break;
                }
                $this->need('ADD');
                $this->eat('COLUMN');
                $start = $this->t[2];
                $column = $this->column();
                $text = substr($this->sql, $start, $this->lastEnd - $start);
                $s = ['op' => 'alter_add', 'table' => $table, 'column' => $column, 'text' => $text];
                break;
            case 'PRAGMA':
                $name = $this->name();
                if ($this->eat('.')) $name = $this->name();
                $arg = null;
                $value = null;
                if ($this->eat('=')) $value = $this->pragmaValue();
                elseif ($this->eat('(')) {
                    $arg = $this->pragmaValue();
                    $this->need(')');
                }
                $s = ['op' => 'pragma', 'name' => $name, 'arg' => $arg, 'value' => $value];
                break;
            case 'DROP':
                if ($this->eat('INDEX')) {
                    $if = $this->eat('IF');
                    if ($if) $this->need('EXISTS');
                    $s = ['op' => 'drop_index', 'index' => $this->name(), 'if' => $if];
                    break;
                }
                if ($this->eat('VIEW')) {
                    $if = $this->eat('IF');
                    if ($if) $this->need('EXISTS');
                    $s = ['op' => 'drop_view', 'name' => $this->name(), 'if' => $if];
                    break;
                }
                $this->need('TABLE');
                $if = $this->eat('IF');
                if ($if) $this->need('EXISTS');
                $s = ['op' => 'drop', 'table' => $this->name(), 'if' => $if];
                break;
            case 'INSERT':
            case 'REPLACE':
                $replace = $op === 'REPLACE';
                $ignore = false;
                if (!$replace && $this->eat('OR')) {
                    if ($this->eat('REPLACE')) $replace = true;
                    elseif ($this->eat('IGNORE')) $ignore = true;
                    elseif (!$this->eat('ABORT')) throw new SqlError('Only INSERT OR REPLACE, IGNORE and ABORT are supported');
                }
                $this->need('INTO');
                $table = $this->name();
                $cols = $this->at('(') ? $this->nameList() : null;
                $rows = [];
                $query = null;
                if ($this->eat('SELECT')) $query = $this->selectBody();
                elseif ($this->eat('WITH')) $query = $this->withSelect();
                else {
                    $this->need('VALUES');
                    $rows = $this->list(function () {
                        $this->need('(');
                        $a = $this->list(fn () => $this->expr());
                        $this->need(')');
                        return $a;
                    });
                }
                $upsert = $this->at('ON') ? $this->upsertClause() : null;
                if (($replace || $ignore) && $upsert !== null)
                    throw new SqlError('OR REPLACE and OR IGNORE cannot be combined with ON CONFLICT');
                // OR IGNORE skips a conflicting row, like ON CONFLICT DO NOTHING.
                if ($ignore) $upsert = ['target' => null, 'sets' => [], 'where' => null];
                $s = [
                    'op' => 'insert',
                    'table' => $table,
                    'cols' => $cols,
                    'rows' => $rows,
                    'query' => $query,
                    'replace' => $replace,
                    'ignore' => $ignore,
                    'upsert' => $upsert
                ];
                break;
            case 'UPDATE':
                $mode = 'abort';
                if ($this->eat('OR')) {
                    if ($this->eat('REPLACE')) $mode = 'replace';
                    elseif ($this->eat('IGNORE')) $mode = 'ignore';
                    elseif (!$this->eat('ABORT')) throw new SqlError('Only UPDATE OR REPLACE, IGNORE and ABORT are supported');
                }
                $table = $this->name();
                $this->need('SET');
                $sets = $this->list(function () {
                    $n = $this->name();
                    $this->need('=');
                    return [$n, $this->expr()];
                });
                $s = [
                    'op' => 'update',
                    'mode' => $mode,
                    'table' => $table,
                    'sets' => $sets,
                    'where' => $this->eat('WHERE') ? $this->expr() : null
                ];
                break;
            case 'DELETE':
                $this->need('FROM');
                $s = [
                    'op' => 'delete',
                    'table' => $this->name(),
                    'where' => $this->eat('WHERE') ? $this->expr() : null
                ];
                break;
            case 'SELECT':
                $s = $this->selectBody();
                break;
            case 'VALUES':
                $s = $this->selectBody(true);
                break;
            case 'WITH':
                [$recursive, $list] = $this->withClause();
                if (in_array($this->token(), ['INSERT', 'REPLACE', 'UPDATE', 'DELETE'], true)) {
                    $with = [$recursive, $list];
                    $op = $this->token();
                    $this->take();
                    continue 2;
                }
                if ($this->eat('VALUES')) $s = $this->selectBody(true);
                elseif ($this->eat('SELECT')) $s = $this->selectBody();
                else throw new SqlError('WITH is only supported before SELECT, VALUES, INSERT, UPDATE or DELETE');
                $s['with'] = $list;
                $s['recursive'] = $recursive;
                break;
            case 'ANALYZE':
                $s = ['op' => 'analyze', 'table' => $this->name()];
                break;
            case 'EXPLAIN':
                $this->need('QUERY');
                $this->need('PLAN');
                $this->need('SELECT');
                $s = $this->selectBody();
                $s['op'] = 'explain';
                break;
            case 'BEGIN':
                $this->eat('DEFERRED');
                $this->eat('TRANSACTION');
                $s = ['op' => 'begin'];
                break;
            // Port of rqlite/sql parseRollbackStatement, parseSavepointStatement, parseReleaseStatement.
            case 'SAVEPOINT':
                $s = ['op' => 'savepoint', 'name' => $this->name()];
                break;
            case 'RELEASE':
                $this->eat('SAVEPOINT');
                $s = ['op' => 'release', 'name' => $this->name()];
                break;
            case 'COMMIT':
            case 'END':
            case 'ROLLBACK':
                $this->eat('TRANSACTION');
                $s = ['op' => $op === 'END' ? 'commit' : strtolower($op)];
                if ($op === 'ROLLBACK' && $this->eat('TO')) {
                    $this->eat('SAVEPOINT');
                    $s = ['op' => 'rollback_to', 'name' => $this->name()];
                }
                break;
            default:
                throw new SqlError('Unsupported statement: ' . $op);
        }
        break;
        }
        if ($with !== null) {
            $s['with'] = $with[1];
            $s['recursive'] = $with[0];
        }
        $this->eat(';');
        if ($this->t[0] !== 'eof') {
            if (in_array($this->token(), self::UNSUPPORTED, true))
                throw new SqlError($this->token() . ' is not supported');
            throw new SqlError('Unsupported syntax near ' . $this->t[1]);
        }
        // Bound flat left-associated trees too, not just recursive parser calls.
        $stack = [[$s, 0]];
        while ($stack) {
            [$node, $depth] = array_pop($stack);
            if ($depth > 128) throw new SqlError('SQL AST nesting limit');
            foreach ($node as $child) if (is_array($child)) $stack[] = [$child, $depth + 1];
        }
        $extra = [];
        if ($this->asof) {
            if (!in_array($s['op'], ['select', 'explain'], true))
                throw new SqlError('FOR SYSTEM_TIME AS OF is only allowed in SELECT: a past snapshot is read-only');
            if (array_diff_key($this->plain, $this->ctes))
                throw new SqlError('FOR SYSTEM_TIME AS OF cannot be mixed with tables read at the current state: give every table of the statement the same clause');
            $extra['asof'] = array_values($this->asof);
        }
        return $s + $extra + ['slots' => $this->slot, 'named' => $this->named, 'used' => array_keys($this->used)];
    }
}

// Legacy PHP type names; native declarations above are authoritative.
