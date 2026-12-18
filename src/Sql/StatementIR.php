<?php
declare(strict_types=1);
namespace GrugletDB\Sql;
// SPDX-License-Identifier: LGPL-3.0-only

/** Transitional execution IR. Only trusted frontend output; not a public wire format. */
final class StatementIR {
    public const VERSION = 1;
    private const OPS = ['select','create','create_view','create_index','create_as',
        'alter_rename','alter_rename_column','alter_drop','alter_add','pragma',
        'drop_index','drop_view','drop','insert','update','delete','analyze','explain',
        'begin','savepoint','release','commit','rollback','rollback_to'];
    private function __construct(private readonly array $node) {}
    public static function fromAst(array $node): self {
        if (!in_array($node['op'] ?? null, self::OPS, true)
            || !is_int($node['slots'] ?? null) || $node['slots'] < 0 || $node['slots'] > 32766
            || !is_array($node['named'] ?? null) || !is_array($node['used'] ?? null)
            || !array_is_list($node['used']))
            throw new SqlError('Invalid statement IR header');
        $seen = [];
        foreach ($node['used'] as $slot) {
            if (!is_int($slot) || $slot < 1 || $slot > $node['slots'] || isset($seen[$slot]))
                throw new SqlError('Invalid statement IR slot');
            $seen[$slot] = true;
        }
        foreach ($node['named'] as $name => $slot) {
            if (!is_string($name) || !is_int($slot) || !isset($seen[$slot]))
                throw new SqlError('Invalid statement IR named binding');
        }
        return new self($node);
    }
    public function operation(): string { return $this->node['op']; }
    public function executionAst(): array { return $this->node; }
}
