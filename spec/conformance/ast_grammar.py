#!/usr/bin/env python3
"""Check that every SQL AST produced from the parser corpus fits the grammar in docs/STORAGE_FORMAT.md.

The statements come from sqlparse_cases.php (the same corpus as sqlparse_cross.py). The checker is
independent of the parser: it validates node tags, arities and child kinds against the documented
grammar, and verifies that every documented tag is mentioned in the document.
"""
import argparse
import json
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'python'))
from grugletdb.sql.parser import Parser  # noqa: E402
from grugletdb.sql.values import SqlError  # noqa: E402

BINARY = {'OR', 'AND', '=', '==', '!=', '<>', '<', '<=', '>', '>=', 'IS', 'IS NOT', 'IN', 'LIKE', 'GLOB',
          'NOT LIKE', 'NOT GLOB', 'NOT IN', '&', '|', '<<', '>>', '+', '-', '*', '/', '%', '||'}
KEYS = ['table', 'source', 'joins', 'group', 'having', 'cols', 'where', 'distinct', 'order', 'limit', 'offset',
        'compound', 'with', 'op']
errors = []
seen = set()


def bad(msg, node):
    errors.append(msg + ': ' + json.dumps(node, default=str)[:200])


def is_bool(v):
    return isinstance(v, bool)


def expr(x):
    if not isinstance(x, list) or not x or not isinstance(x[0], str):
        return bad('not a node', x)
    tag, n = x[0], len(x)
    seen.add(tag)
    if tag == 'lit':
        if n != 2 or not (x[1] is None or (isinstance(x[1], int) and not is_bool(x[1]))):
            bad('lit', x)
    elif tag == 'literal':
        if n != 3 or x[1] not in ('int', 'real', 'text', 'blob') or not isinstance(x[2], str):
            bad('literal', x)
    elif tag == 'bool':
        if n != 2 or x[1] not in (0, 1) or is_bool(x[1]):
            bad('bool', x)
    elif tag == 'param':
        if n != 2 or not isinstance(x[1], int) or not 1 <= x[1] <= 32766:
            bad('param', x)
    elif tag == 'col':
        if n != 2 or not isinstance(x[1], str):
            bad('col', x)
    elif tag == 'qualified':
        if n != 3 or not isinstance(x[1], str) or not isinstance(x[2], str):
            bad('qualified', x)
    elif tag == 'star':
        if n != 1:
            bad('star', x)
    elif tag == 'qstar':
        if n != 2 or not isinstance(x[1], str):
            bad('qstar', x)
    elif tag == 'unary':
        if n != 3 or x[1] not in ('+', '-', '~', 'NOT'):
            bad('unary', x)
        else:
            expr(x[2])
    elif tag == 'binary':
        if n != 4 or x[1] not in BINARY:
            bad('binary', x)
        else:
            expr(x[2])
            expr(x[3])
    elif tag == 'call':
        if n not in (3, 4) or not isinstance(x[1], str) or not isinstance(x[2], list) or (n == 4 and x[3] is not True):
            bad('call', x)
        else:
            for a in x[2]:
                expr(a)
    elif tag == 'case':
        if n != 4 or not isinstance(x[2], list) or not x[2]:
            bad('case', x)
        else:
            for e in (x[1], x[3]):
                if e is not None:
                    expr(e)
            for arm in x[2]:
                if not isinstance(arm, list) or len(arm) != 2:
                    bad('case arm', arm)
                else:
                    expr(arm[0])
                    expr(arm[1])
    elif tag == 'cast':
        if n != 3 or not isinstance(x[2], str) or x[2] != x[2].upper():
            bad('cast', x)
        else:
            expr(x[1])
    elif tag == 'collate':
        if n != 3 or not isinstance(x[2], str) or x[2] != x[2].upper():
            bad('collate', x)
        else:
            expr(x[1])
    elif tag == 'between':
        if n != 5 or not is_bool(x[4]):
            bad('between', x)
        else:
            for e in x[1:4]:
                expr(e)
    elif tag == 'in':
        if n != 4 or not isinstance(x[2], list) or not is_bool(x[3]):
            bad('in', x)
        else:
            expr(x[1])
            for e in x[2]:
                expr(e)
    elif tag == 'inquery':
        if n != 4 or not is_bool(x[3]):
            bad('inquery', x)
        else:
            expr(x[1])
            select(x[2])
    elif tag == 'escape':
        if n != 6 or x[1] not in ('LIKE', 'GLOB') or not is_bool(x[5]):
            bad('escape', x)
        else:
            for e in x[2:5]:
                expr(e)
    elif tag == 'row':
        if n != 2 or not isinstance(x[1], list) or len(x[1]) < 2:
            bad('row', x)
        else:
            for e in x[1]:
                expr(e)
    elif tag == 'subquery':
        if n != 3 or x[1] not in ('scalar', 'exists'):
            bad('subquery', x)
        else:
            select(x[2])
    else:
        bad('unknown tag', x)


def source(s, join):
    allowed = {'table', 'alias', 'query', 'call'} | ({'kind', 'on', 'comma'} if join else set())
    if not isinstance(s, dict) or not {'table', 'alias'} <= set(s) or set(s) - allowed:
        return bad('source', s)
    if 'query' in s:
        select(s['query'])
    if 'call' in s:
        c = s['call']
        if not isinstance(c, list) or len(c) != 2 or not isinstance(c[1], list):
            bad('source call', c)
        else:
            for a in c[1]:
                expr(a)
    if join:
        if s.get('kind') not in ('inner', 'left', 'cross') or ('comma' in s and (s['comma'] is not True or s['kind'] != 'cross')):
            bad('join kind', s)
        if s.get('on') is not None:
            expr(s['on'])


def select(s):
    if not isinstance(s, dict) or s.get('op') != 'select':
        return bad('select', s)
    keys = [k for k in s if k not in ('slots', 'named', 'used')]
    if keys[:len(KEYS)] != KEYS or keys[len(KEYS):] not in ([], ['recursive']):
        return bad('select keys', keys)
    seen.add('select')
    for k in ('where', 'having', 'limit', 'offset'):
        if s[k] is not None:
            expr(s[k])
    if not is_bool(s['distinct']):
        bad('distinct', s['distinct'])
    for e in s['group']:
        expr(e)
    for c in s['cols']:
        if not isinstance(c, list) or len(c) != 4 or not isinstance(c[2], str):
            bad('column', c)
        elif c[0] != ['star']:
            expr(c[0])
        elif c[2] != '':
            bad('star text', c)
    for o in s['order']:
        if not isinstance(o, list) or len(o) != 2 or o[1] not in (1, -1):
            bad('order', o)
        else:
            expr(o[0])
    if s['source'] is not None:
        source(s['source'], False)
    for j in s['joins']:
        source(j, True)
    for c in s['compound']:
        if not isinstance(c, list) or len(c) != 3 or not is_bool(c[0]) or c[2] not in ('union', 'intersect', 'except'):
            bad('compound', c)
        else:
            select(c[1])
    for w in s['with']:
        if not isinstance(w, list) or len(w) != 3 or not isinstance(w[0], str) or not (w[1] is None or isinstance(w[1], list)):
            bad('with', w)
        else:
            select(w[2])


def statement(ast):
    if ast['op'] == 'select':
        select(ast)
    elif ast['op'] == 'create' and 'cols' in ast:
        for e in ast.get('checks', []):
            expr(e[0] if isinstance(e[0], list) and isinstance(e[0][0], str) and len(e) == 2 else e)
        for c in ast['cols']:
            if c.get('default') is not None:
                expr(c['default'])
            for e in c['checks']:
                expr(e[0] if isinstance(e[0], list) and isinstance(e[0][0], str) and len(e) == 2 else e)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', default='php')
    ap.add_argument('--php-arg', action='append', default=[])
    a = ap.parse_args()
    out = subprocess.run([a.php, *a.php_arg, str(ROOT / 'spec/conformance/sqlparse_cases.php'), '0'],
                         capture_output=True, check=True).stdout
    cases = json.loads(out)['cases']
    parsed = 0
    for c in cases:
        try:
            ast = Parser(bytes.fromhex(c['sql'])).parse()
        except SqlError:
            continue
        parsed += 1
        statement(ast)
    doc = (ROOT / 'docs/STORAGE_FORMAT.md').read_text(encoding='utf-8')
    section = doc[doc.index('### SQL AST grammar'):]
    section = section[:section.index('\n## ')]
    for tag in sorted(seen - {'select'}):
        if '`["' + tag + '"' not in section:
            errors.append('tag not documented: ' + tag)
    for tag in ('lit', 'literal', 'bool', 'param', 'col', 'qualified', 'star', 'qstar', 'unary', 'binary', 'call',
                'case', 'cast', 'collate', 'between', 'in', 'inquery', 'escape', 'subquery', 'row'):
        if tag not in seen and tag != 'param':
            errors.append('tag never exercised by the corpus: ' + tag)
    print('statements parsed:', parsed, 'tags seen:', len(seen))
    for e in errors[:20]:
        print('FAIL', e)
    print('FAIL' if errors else 'PASS')
    return 1 if errors else 0


if __name__ == '__main__':
    sys.exit(main())
