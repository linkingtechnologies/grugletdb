<?php
declare(strict_types=1);

namespace GrugletDB\Sql;

// SPDX-License-Identifier: LGPL-3.0-only
require_once __DIR__ . '/Parser.php';

/**
 * Trusted frontend extension point. Compiles user SQL into the existing
 * execution AST, including binding metadata. Not a security sandbox.
 * Catalog SQL must remain readable by the native SQLite-compatible parser.
 */
interface SqlDialect {
    public function name(): string;
    public function compile(string $sql): array;
}

final class SQLiteDialect implements SqlDialect {
    public function name(): string { return 'sqlite'; }

    public function compile(string $sql): array {
        return (new Parser($sql))->parse();
    }
}

/**
 * Restricted MySQL-inspired syntax frontend, NOT a MySQL semantic emulator.
 * Native storage, coercions, functions and transaction rules remain authoritative.
 */
final class MySQLDialect implements SqlDialect {
    public function name(): string { return 'mysql-subset'; }

    public function compile(string $sql): array {
        if (strlen($sql)>1048576 || str_contains($sql,"\0"))
            throw new SqlError('Invalid SQL length or NUL');
        // Validate lexical ambiguities before using the native lexer. In particular
        // MySQL executable comments must never be silently discarded.
        $this->checkLexicalSubset($sql);
        $lexer=new Lexer($sql);
        $tokens=[];
        do {
            $t=$lexer->scan();
            if (count($tokens)>=32768) throw new SqlError('SQL token budget exceeded');
            $tokens[]=$t;
            if ($t[0]==='word' && in_array(strtoupper($t[1]),[
                'IGNORE','AUTO_INCREMENT','UNSIGNED','ZEROFILL','DUPLICATE',
                'ENGINE','STRAIGHT_JOIN','DIV','MOD','XOR','REGEXP','RLIKE',
                'SQL_CALC_FOUND_ROWS','COLLATION','CHARSET'
            ],true)) throw new SqlError('Unsupported MySQL subset token: '.$t[1]);
            if ($t[0]==='op' && $t[1]==='||') throw new SqlError('Ambiguous MySQL operator');
            if ($t[0]==='bind' && $t[1]!=='?') throw new SqlError('MySQL subset requires positional ? parameters');
        } while ($t[0]!=='eof');
        $word=static fn(array $t,string $w):bool=>$t[0]==='word' && strtoupper($t[1])===$w;
        $first=$tokens[0];
        if ($word($first,'START')) {
            if (!$word($tokens[1]??['',''],'TRANSACTION'))
                throw new SqlError('Expected START TRANSACTION');
            // Let the native parser reject extra transaction options/statements.
            $sql=substr($sql,0,$first[2]).'BEGIN'.substr($sql,$tokens[1][3]);
        } else {
            if ($first[0]!=='word' || !in_array(strtoupper($first[1]),[
                'SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','DROP',
                'BEGIN','COMMIT','ROLLBACK','SAVEPOINT','RELEASE','WITH'
            ],true)) throw new SqlError('Unsupported MySQL subset statement');
            // Reject non-equivalent SQLite conflict clauses rather than implying
            // that MySQL INSERT IGNORE or REPLACE have identical behavior.
            foreach ($tokens as $i=>$t) {
                if (($word($t,'INSERT') || $word($t,'UPDATE')) && $word($tokens[$i+1]??['',''],'OR'))
                    throw new SqlError('Unsupported conflict clause');
                if ($word($t,'ON') && $word($tokens[$i+1]??['',''],'CONFLICT'))
                    throw new SqlError('Unsupported conflict clause');
            }
        }
        return (new SQLiteDialect())->compile($sql);
    }

    private function checkLexicalSubset(string $sql): void {
        $n=strlen($sql);
        for ($i=0;$i<$n;++$i) {
            $c=$sql[$i];$next=$sql[$i+1]??'';
            if ($c==="'" || $c===chr(96)) {
                $closed=false;
                while (++$i<$n) {
                    if ($sql[$i]==="\\" && $c==="'") throw new SqlError('MySQL backslash escapes unsupported');
                    if ($sql[$i]!==$c) continue;
                    if (($sql[$i+1]??'')===$c) {++$i;continue;}
                    $closed=true;break;
                }
                if (!$closed) throw new SqlError('Unterminated quoted token');
            } elseif ($c==='"' || $c==='[' || $c==='#') {
                throw new SqlError('Unsupported MySQL subset quoting or comment');
            } elseif ($c==='/' && $next==='*') {
                if (in_array($sql[$i+2]??'',['!','+'],true)) throw new SqlError('Executable comments or hints unsupported');
                $end=strpos($sql,'*/',$i+2);
                if ($end===false) throw new SqlError('Unterminated comment');
                $i=$end+1;
            } elseif ($c==='-' && $next==='-') {
                $space=$sql[$i+2]??'';
                if ($space==='' || !str_contains(" \t\r\n\v\f",$space)) throw new SqlError('Ambiguous MySQL line comment');
                $end=strpos($sql,"\n",$i+2);
                $i=$end===false?$n:$end;
            }
        }
    }
}
