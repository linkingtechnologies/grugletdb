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
    // Time travel (FOR SYSTEM_TIME AS OF) is a native extension; the other frontends build this dialect without it.
    public function __construct(private bool $timeTravel = true) {}

    public function name(): string { return 'sqlite'; }

    public function compile(string $sql): array {
        return (new Parser($sql, false, $this->timeTravel))->parse();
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
        return (new SQLiteDialect(false))->compile($sql);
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

/**
 * SQL-92 entry-level syntax frontend, NOT a conforming SQL-92 implementation. It rewrites the SQL-92 spellings it
 * knows into the native syntax; types, coercions and functions keep their native (SQLite) semantics.
 */
final class Sql92Dialect implements SqlDialect {
    private string $sql = '';
    private ?string $mode = null;
    private bool $quantified = false;

    public function name(): string { return 'sql92-entry'; }

    /** @var array<string,array> compiled statements by SQL text; the AST is plain data, so a cached copy is safe */
    private array $cache=[];

    public function compile(string $sql): array {
        if (isset($this->cache[$sql])) return $this->cache[$sql];
        $ast=$this->build($sql);
        if (strlen($sql)<=4096) {
            if (count($this->cache)>=256) $this->cache=[];
            $this->cache[$sql]=$ast;
        }
        return $ast;
    }

    private function build(string $sql): array {
        if (strlen($sql)>1048576 || str_contains($sql,"\0"))
            throw new SqlError('Invalid SQL length or NUL');
        $this->sql=$sql;
        $lexer=new Lexer($sql);
        $tokens=[];
        while (($t=$lexer->scan())[0]!=='eof') {
            if (count($tokens)>=32768) throw new SqlError('SQL token budget exceeded');
            $tokens[]=$t;
        }
        if (!$tokens) throw new SqlError('Empty statement');
        // Checked on the tokens: the TIMESTAMP literal that follows would otherwise be rewritten as a SQL-92 one first.
        foreach ($tokens as $i=>$x)
            if ($this->is($x,['FOR']) && isset($tokens[$i+3]) && $this->is($tokens[$i+1],['SYSTEM_TIME'])
                && $this->is($tokens[$i+2],['AS']) && $this->is($tokens[$i+3],['OF']))
                throw new SqlError('FOR SYSTEM_TIME AS OF is not supported by this SQL dialect');
        $tokens=$this->statement($tokens);
        $check=$this->checkOption($tokens);
        $this->quantified=false;
        $out=[];
        foreach ($this->rewrite($tokens) as $t) $out[]=$t[2]<0 ? $t[1] : substr($sql,$t[2],$t[3]-$t[2]);
        // A stored definition is read back by the native parser, which has neither quantified comparisons nor
        // NATURAL/USING joins; the flag covers all of them.
        if ($this->quantified && $this->is($tokens[0],['CREATE','ALTER']))
            throw new SqlError('Quantified comparison or NATURAL/USING join is not allowed in a stored definition');
        $ast=(new Parser(implode(' ',$out),$this->quantified,false))->parse();
        if ($this->mode!==null) $ast['mode']=$this->mode;
        if ($check) $ast['check']=true;
        if (in_array($ast['op'],['insert','update','delete'],true)) $ast['view']=true;
        return $ast;
    }

    // CREATE VIEW ... WITH [CASCADED|LOCAL] CHECK OPTION: the clause is cut off the tokens; the view stores it as a flag.
    private function checkOption(array &$t): bool {
        $n=count($t);
        $end=$n;
        if ($end && self::op($t[$end-1],';')) --$end;
        if ($end<3 || !$this->is($t[$end-1],['OPTION']) || !$this->is($t[$end-2],['CHECK'])) return false;
        $from=$end-2;
        if ($from>0 && $this->is($t[$from-1],['CASCADED','LOCAL'])) --$from;
        if ($from<1 || !$this->is($t[$from-1],['WITH']) || !$this->is($t[0],['CREATE'])) throw new SqlError('Unsupported CHECK OPTION syntax');
        $head=array_slice($t,0,$from-1);
        $views=array_filter($head,fn($x)=>$this->is($x,['VIEW']));
        if (!$views) throw new SqlError('WITH CHECK OPTION applies to views');
        $t=array_merge($head,array_slice($t,$end));
        return true;
    }

    private static function syn(string $kind,string $text): array { return [$kind,$text,-1,-1]; }

    private function is(array $t,array $words): bool {
        return $t[0]==='word' && in_array(strtoupper($t[1]),$words,true);
    }

    private static function op(?array $t,string $v): bool { return $t!==null && $t[0]==='op' && $t[1]===$v; }

    private function statement(array $t): array {
        static $allowed=['SELECT','INSERT','UPDATE','DELETE','CREATE','ALTER','DROP','BEGIN','COMMIT','ROLLBACK',
            'SAVEPOINT','RELEASE','WITH','START'];
        if (!$this->is($t[0],$allowed)) throw new SqlError('Unsupported SQL-92 entry statement');
        foreach ($t as $i=>$x) {
            if (($this->is($x,['INSERT','UPDATE']) && isset($t[$i+1]) && $this->is($t[$i+1],['OR']))
                || ($this->is($x,['ON']) && isset($t[$i+1]) && $this->is($t[$i+1],['CONFLICT'])))
                throw new SqlError('Unsupported conflict clause');
        }
        if ($this->is($t[0],['START'])) {
            if (!isset($t[1]) || !$this->is($t[1],['TRANSACTION'])) throw new SqlError('Expected START TRANSACTION');
            $t=array_merge([self::syn('word','BEGIN')],array_slice($t,2));
        } elseif ($this->is($t[0],['BEGIN','COMMIT','ROLLBACK']) && isset($t[1]) && $this->is($t[1],['WORK'])) {
            array_splice($t,1,1);
        }
        $n=count($t);
        $this->mode=null;
        if ($this->is($t[0],['DROP']) && $this->is($t[$n-1],['RESTRICT','CASCADE'])) {
            if (!isset($t[1]) || !$this->is($t[1],['TABLE','VIEW'])) throw new SqlError('DROP ... RESTRICT|CASCADE applies to tables and views');
            $this->mode=strtolower($t[$n-1][1]);
            array_pop($t);
            --$n;
        }
        // FETCH FIRST|NEXT [n] ROW|ROWS ONLY closes a query: native LIMIT.
        for ($i=0,$depth=0;$i<$n;++$i) {
            if (self::op($t[$i],'(')) ++$depth;
            elseif (self::op($t[$i],')')) --$depth;
            elseif ($depth===0 && $this->is($t[$i],['FETCH'])) {
                $j=$i+1;
                if (!isset($t[$j]) || !$this->is($t[$j],['FIRST','NEXT'])) throw new SqlError('Unsupported FETCH syntax');
                ++$j;
                $count=self::syn('int','1');
                if (isset($t[$j]) && in_array($t[$j][0],['int','bind'],true)) $count=$t[$j++];
                if (!isset($t[$j],$t[$j+1]) || !$this->is($t[$j],['ROW','ROWS']) || !$this->is($t[$j+1],['ONLY']))
                    throw new SqlError('Unsupported FETCH syntax');
                $rest=array_slice($t,$j+2);
                if ($rest && !(count($rest)===1 && self::op($rest[0],';'))) throw new SqlError('Unsupported FETCH syntax');
                $t=array_merge(array_slice($t,0,$i),[self::syn('word','LIMIT'),$count],$rest);
                break;
            }
        }
        return $t;
    }

    private function close(array $t,int $open): int {
        for ($i=$open,$depth=0;$i<count($t);++$i) {
            if (self::op($t[$i],'(')) ++$depth;
            elseif (self::op($t[$i],')') && --$depth===0) return $i;
        }
        throw new SqlError('Unbalanced parentheses');
    }

    private function top(array $t,string $word): int {
        for ($i=0,$depth=0;$i<count($t);++$i) {
            if (self::op($t[$i],'(')) ++$depth;
            elseif (self::op($t[$i],')')) --$depth;
            elseif ($depth===0 && $this->is($t[$i],[$word])) return $i;
        }
        return -1;
    }

    private function part(array $t): array {
        if (!$t) throw new SqlError('Empty function argument');
        return $this->rewrite($t);
    }

    private function call(string $name,array $in): array {
        $w=fn(string $v)=>self::syn('word',$v);
        $o=fn(string $v)=>self::syn('op',$v);
        switch ($name) {
            case 'CHAR_LENGTH':
            case 'CHARACTER_LENGTH':
                return array_merge([$w('LENGTH'),$o('(')],$this->part($in),[$o(')')]);
            case 'OCTET_LENGTH':
                return array_merge([$w('LENGTH'),$o('('),$w('CAST'),$o('(')],$this->part($in),[$w('AS'),$w('BLOB'),$o(')'),$o(')')]);
            case 'SUBSTRING':
                $f=$this->top($in,'FROM');
                if ($f<0) return array_merge([$w('SUBSTR'),$o('(')],$this->part($in),[$o(')')]);
                $rest=array_slice($in,$f+1);
                $g=$this->top($rest,'FOR');
                $out=array_merge([$w('SUBSTR'),$o('(')],$this->part(array_slice($in,0,$f)),[$o(',')]);
                if ($g<0) return array_merge($out,$this->part($rest),[$o(')')]);
                return array_merge($out,$this->part(array_slice($rest,0,$g)),[$o(',')],$this->part(array_slice($rest,$g+1)),[$o(')')]);
            case 'TRIM':
                $f=$this->top($in,'FROM');
                if ($f<0) return array_merge([$w('TRIM'),$o('(')],$this->part($in),[$o(')')]);
                $head=array_slice($in,0,$f);
                $fn='TRIM';
                if ($head && $this->is($head[0],['BOTH','LEADING','TRAILING'])) {
                    $fn=['BOTH'=>'TRIM','LEADING'=>'LTRIM','TRAILING'=>'RTRIM'][strtoupper($head[0][1])];
                    $head=array_slice($head,1);
                }
                $out=array_merge([$w($fn),$o('(')],$this->part(array_slice($in,$f+1)));
                if ($head) $out=array_merge($out,[$o(',')],$this->part($head));
                return array_merge($out,[$o(')')]);
            default:
                $f=$this->top($in,'IN');
                if ($f<0) throw new SqlError('Expected POSITION(x IN y)');
                return array_merge([$w('INSTR'),$o('(')],$this->part(array_slice($in,$f+1)),[$o(',')],
                    $this->part(array_slice($in,0,$f)),[$o(')')]);
        }
    }

    private function typed(string $type,string $text): void {
        $date='(?:[0-9]{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12][0-9]|3[01]))';
        $time='(?:(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]+)?)';
        $re=['DATE'=>$date,'TIME'=>$time,'TIMESTAMP'=>$date.' '.$time][$type];
        if (!preg_match('/\A'.$re.'\z/',$text)) throw new SqlError('Invalid '.$type.' literal');
    }

    private function rewrite(array $t): array {
        $out=[];
        for ($i=0,$n=count($t);$i<$n;++$i) {
            $x=$t[$i];
            if ($x[0]==='op' && in_array($x[1],['=','<>','!=','<','>','<=','>='],true) && $i+2<$n
                && $this->is($t[$i+1],['ALL','ANY','SOME']) && self::op($t[$i+2],'(')) {
                $all=strtoupper($t[$i+1][1])==='ALL';
                if ($x[1]==='=' && !$all) {
                    $out[]=self::syn('word','IN');
                    ++$i;
                    continue;
                }
                if (($x[1]==='<>' || $x[1]==='!=') && $all) {
                    array_push($out,self::syn('word','NOT'),self::syn('word','IN'));
                    ++$i;
                    continue;
                }
                $this->quantified=true;
            }
            if ($this->is($x,['NATURAL','USING'])) $this->quantified=true;
            if ($this->is($x,['RIGHT','FULL']) && $i+1<$n && $this->is($t[$i+1],['JOIN','OUTER'])) $this->quantified=true;
            if ($i>0 && $this->is($x,['CORRESPONDING']) && $this->is($t[$i-1],['UNION','INTERSECT','EXCEPT','ALL'])) $this->quantified=true;
            if ($x[0]==='word' && $i+1<$n && self::op($t[$i+1],'(')
                && ($name=strtoupper($x[1])) && in_array($name,['CHAR_LENGTH','CHARACTER_LENGTH','OCTET_LENGTH','SUBSTRING','TRIM','POSITION'],true)) {
                $close=$this->close($t,$i+1);
                array_push($out,...$this->call($name,array_slice($t,$i+2,$close-$i-2)));
                $i=$close;
                continue;
            }
            if ($this->is($x,['DATE','TIME','TIMESTAMP']) && $i+1<$n && $t[$i+1][0]==='text') {
                $this->typed(strtoupper($x[1]),$t[$i+1][1]);
                $out[]=$t[++$i];
                continue;
            }
            $out[]=$x;
        }
        return $out;
    }
}
