# SPDX-License-Identifier: LGPL-3.0-only
"""Lists built from the request: chosen filter and sort columns, bound values, pagination, latest record."""
from .data import Data, registry, ORGS

COLUMNS = ['cognome', 'nome', 'organizzazione', 'provincia', 'servizio', 'datainizioattestato', 'numggbenlegge',
           'codicefiscale', 'last_upd']


def script(data: Data):
    steps = registry(data, 150, 30, 120)
    rng = data.rng
    sample = {'cognome': ['Rossi', "D'Angelo", 'nessuno'], 'nome': ['Anna', ''], 'organizzazione': ORGS,
              'provincia': ['MI', 'PV', ''], 'servizio': ['CUCINA', 'USCITA DEFINITIVA'],
              'datainizioattestato': ['2024-02-29', '2024-03-02'], 'numggbenlegge': [0, 2, '2'],
              'codicefiscale': ['CF0001X', 'CF0010X'], 'last_upd': ['2024-02-28 12:00:00']}

    def condition():
        column = rng.choice(COLUMNS)
        kind = rng.choice(['=', '<>', '<', '>=', 'is', 'isnot', 'empty', 'in', 'notin', 'like'])
        if kind == 'is':
            return f'{column} IS NULL', []
        if kind == 'isnot':
            return f'{column} IS NOT NULL', []
        if kind == 'empty':
            return f"({column} IS NULL OR {column} = '')", []
        if kind in ('in', 'notin'):
            values = [rng.choice(sample[column]) for _ in range(rng.choice([1, 2, 5, 40]))]
            marks = ','.join('?' * len(values))
            return f'{column} {"IN" if kind == "in" else "NOT IN"} ({marks})', values
        if kind == 'like':
            return f'{column} LIKE ?', ['%' + str(rng.choice(sample[column]))[1:3] + '%']
        return f'{column} {kind} ?', [rng.choice(sample[column] + [None])]

    for _ in range(90):
        a, pa = condition()
        b, pb = condition()
        c, pc = condition()
        where = rng.choice([f'{a} AND {b}', f'({a} OR {b}) AND {c}', f'{a} OR ({b} AND {c})', f'NOT ({a}) AND {b}'])
        used = where.count('?')
        values = (pa + pb + pc)[:used]
        if len(values) != used:
            continue
        order = ', '.join(f'{col} {rng.choice(["ASC", "DESC"])}' for col in rng.sample(COLUMNS, rng.choice([1, 2, 3])))
        limit, offset = rng.choice([1, 10, 25]), rng.choice([0, 0, 5, 40, 100000])
        shown = ', '.join(rng.sample(COLUMNS, 3))
        steps.append([f'SELECT COUNT(*) FROM volontari WHERE {where}', values])
        steps.append([f'SELECT id, {shown} FROM volontari WHERE {where} ORDER BY {order}, id LIMIT ? OFFSET ?', values + [limit, offset]])
    for column in COLUMNS:
        steps.append(f'SELECT id, {column} FROM volontari ORDER BY {column}, id LIMIT 12')
        steps.append(f'SELECT id, {column} FROM volontari ORDER BY {column} DESC, id LIMIT 12 OFFSET 140')
    steps += [
        ['SELECT id FROM volontari ORDER BY id LIMIT ? OFFSET ?', [5, 1000000000]],
        ['SELECT id FROM volontari ORDER BY id LIMIT ? OFFSET ?', [-1, 145]],
        ['SELECT id FROM volontari ORDER BY id LIMIT ?', [0]],
        ['SELECT id FROM volontari ORDER BY id LIMIT ? OFFSET ?', ['3', '2']],
        'SELECT a, dataora FROM movimenti ORDER BY dataora DESC, id DESC LIMIT 1',
        ["SELECT a FROM movimenti WHERE TRIM(risorsa) = ? ORDER BY dataora DESC, id DESC LIMIT 1", ['AB001CD']],
        ["SELECT a FROM movimenti WHERE TRIM(risorsa) = ? ORDER BY dataora DESC, id LIMIT 1", ['nessuno']],
        'SELECT dataora, COUNT(*) FROM movimenti GROUP BY dataora ORDER BY dataora DESC LIMIT 5',
        'SELECT id FROM movimenti ORDER BY dataora DESC, id DESC LIMIT 10',
        'SELECT MAX(dataora), MAX(id), MIN(id) FROM movimenti',
        ['SELECT id, cognome FROM volontari WHERE cognome = :c AND nome = :n ORDER BY id', {'c': 'Rossi', 'n': 'Anna'}],
        ['SELECT id FROM volontari WHERE (provincia = ?1 OR organizzazione = ?2) AND provincia <> ?1 ORDER BY id', ['MI', ORGS[0]]],
    ]
    return steps
