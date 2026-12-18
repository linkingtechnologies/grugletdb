<?php

declare(strict_types=1);

namespace GrugletDB\Sql;

// Port of the scanner dispatch, quoted token, bind, blob and number algorithms
// in rqlite/sql scanner.go, revision 5c0832fea6e181e88826f212bff8107fa0a6947e.
// Copyright (c) 2020 Ben Johnson; MIT, see licenses/rqlite-sql-MIT.txt.
// Modified for PHP byte strings and a deliberately restricted SQL grammar.
final class SqlError extends \RuntimeException {}

final class Lexer {
    private int $i = 0;
    private int $start = 0;

    public function __construct(private string $sql) {}

    private function peek(int $n = 0): string {
        return $this->sql[$this->i + $n] ?? '';
    }

    private function read(): string {
        return $this->sql[$this->i++] ?? '';
    }

    private static function digit(string $c): bool {
        return $c !== '' && ord($c) >= 48 && ord($c) <= 57;
    }

    private static function alpha(string $c): bool {
        return $c !== '' && ((ord($c) >= 97 && ord($c) <= 122) || (ord($c) >= 65 && ord($c) <= 90) || ord($c) >= 128);
    }

    private static function ident(string $c): bool {
        return self::alpha($c) || self::digit($c) || $c === '_' || $c === '$';
    }

    private static function hex(string $c): bool {
        return self::digit($c) || ($c !== '' && str_contains('abcdefABCDEF', $c));
    }

    private function quoted(string $quote): string {
        $out = '';
        while (($ch = $this->read()) !== '') {
            if ($ch === $quote) {
                if ($quote !== ']' && $this->peek() === $quote) {
                    $this->read();
                    $out .= $quote;
                    continue;
                }
                return $out;
            }
            $out .= $ch;
        }
        throw new SqlError('Unterminated quoted token');
    }

    private function number(): array {
        $buf = '';
        $kind = 'int';
        if ($this->peek() === '0') {
            $buf .= $this->read();
            if (in_array($this->peek(), ['x', 'X'], true)) {
                $this->read();
                $buf .= 'x';
                while (self::hex($this->peek())) $buf .= $this->read();
                if (strlen($buf) === 2 || strlen($buf) > 18) throw new SqlError('Invalid hexadecimal integer');
                return ['int', $buf];
            }
        }
        while (self::digit($this->peek())) $buf .= $this->read();
        if ($this->peek() === '.') {
            $kind = 'real';
            $buf .= $this->read();
            while (self::digit($this->peek())) $buf .= $this->read();
        }
        if ($buf === '.') return ['op', '.'];
        if (in_array($this->peek(), ['e', 'E'], true)) {
            $kind = 'real';
            $buf .= $this->read();
            if (in_array($this->peek(), ['+', '-'], true)) $buf .= $this->read();
            if (!self::digit($this->peek())) throw new SqlError('Invalid exponent');
            while (self::digit($this->peek())) $buf .= $this->read();
        }
        return [$kind, $buf];
    }

    // Tokens are [kind, text, start offset, end offset]; the offsets give the original SQL text.
    public function scan(): array {
        $token = $this->token();
        $token[2] = $this->start;
        $token[3] = $this->i;
        return $token;
    }

    private function token(): array {
        while (true) {
            $this->start = $this->i;
            $ch = $this->peek();
            if ($ch === '') return ['eof', ''];
            if (str_contains(" \t\r\n\v\f", $ch)) {
                $this->read();
                continue;
            }
            if (self::digit($ch) || $ch === '.') return $this->number();
            if (($ch === 'x' || $ch === 'X') && $this->peek(1) === "'") {
                $this->read();
                $this->read();
                $buf = '';
                while (self::hex($this->peek())) $buf .= $this->read();
                if ($this->read() !== "'" || strlen($buf) % 2) throw new SqlError('Invalid blob literal');
                return ['blob', $buf];
            }
            if (self::alpha($ch) || $ch === '_') {
                $buf = '';
                while (self::ident($this->peek())) $buf .= $this->read();
                return ['word', $buf];
            }
            if (in_array($ch, ['"', '`', '[', "'"], true)) {
                $this->read();
                return [$ch === "'" ? 'text' : 'ident', $this->quoted($ch === '[' ? ']' : $ch)];
            }
            if (in_array($ch, ['?', ':', '@', '$'], true)) {
                $buf = $this->read();
                if ($ch === '?') {
                    while (self::digit($this->peek())) $buf .= $this->read();
                } else {
                    while (self::ident($this->peek())) $buf .= $this->read();
                    if (strlen($buf) === 1) throw new SqlError('Invalid parameter');
                    if ($ch === '$') {
                        while ($this->peek() === ':') {
                            $buf .= $this->read();
                            if ($this->peek() !== ':') throw new SqlError('Invalid parameter');
                            $buf .= $this->read();
                            while (self::ident($this->peek())) $buf .= $this->read();
                        }
                        if ($this->peek() === '(') {
                            while (true) {
                                $c = $this->read();
                                if ($c === '' || str_contains(" \t\n\r\v\f", $c))
                                    throw new SqlError('Invalid parameter');
                                $buf .= $c;
                                if ($c === ')') break;
                            }
                        }
                    }
                }
                return ['bind', $buf];
            }
            $ch = $this->read();
            $next = $this->peek();
            if ($ch === '-' && $next === '-') {
                while (($c = $this->read()) !== '' && $c !== "\n") {}
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $this->read();
                while (($c = $this->read()) !== '') {
                    if ($c === '*' && $this->peek() === '/') {
                        $this->read();
                        break;
                    }
                }
                continue;
            }
            if (in_array($ch . $next, ['!=', '==', '<=', '>=', '<>', '<<', '>>', '||'], true))
                return ['op', $ch . $this->read()];
            if (str_contains(';(),=<> &|+-*/%~', $ch)) return ['op', $ch];
            throw new SqlError('Invalid token at byte ' . ($this->i - 1));
        }
    }
}

// Legacy PHP type names; native declarations above are authoritative.
