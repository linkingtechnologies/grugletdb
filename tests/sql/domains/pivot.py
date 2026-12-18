# SPDX-License-Identifier: LGPL-3.0-only
"""Pivot queries built at run time: one MAX(CASE ...) column per value, aliases in backticks."""
from .data import Data, VOLUNTEERS, SHIFTS, NAMES, create, insert, load, q

PREACCR = ('turno VARCHAR(250), organizzazione VARCHAR(250), codicefiscale VARCHAR(16), cognome VARCHAR(250), '
           'nome VARCHAR(250), servizio VARCHAR(250), pernottamento VARCHAR(250)')
FIELDS = 'organizzazione, codicefiscale, cognome, nome'


def backtick(label):
    return '`' + label.replace('`', '``') + '`'


def pivot(shifts, column, registered=False, where=None, order=False):
    cases = ''.join(f',\n  MAX(CASE WHEN turno = {q(t)} THEN {column} ELSE \'\' END) AS {backtick(t)}' for t in shifts)
    exists = (", CASE WHEN EXISTS (SELECT 1 FROM volontari WHERE volontari.codicefiscale = preaccreditati.codicefiscale) "
              "THEN 'REGISTRATO' ELSE 'Non registrato' END AS `REGISTRAZIONE`") if registered else ''
    sql = f'SELECT {FIELDS}{exists}{cases} FROM preaccreditati'
    if where:
        sql += f' WHERE turno = {q(where)}'
    sql += f' GROUP BY {FIELDS}'
    return sql + (f' ORDER BY {FIELDS}' if order else '')


def script(data: Data):
    shifts = SHIFTS + [f'G{i:02d}' for i in range(1, 101 - len(SHIFTS))]
    codes = data.codes(18)
    rows = []
    for i in range(220):
        person = data.rng.randrange(len(codes))
        rows.append(dict(data.base(i), turno=data.maybe(data.pick(shifts[:12]) if i % 3 else data.pick(shifts), 0.03, 0.02),
                         organizzazione=f'org {person % 4}', codicefiscale=codes[person] if person else None,
                         cognome=f'cognome {person}', nome=NAMES[person % len(NAMES)],
                         servizio=data.maybe(data.pick(['CUCINA', 'SALA RADIO', "l'altro", 'x`y'])),
                         pernottamento=data.pick(['S', 'N', None])))
    # Two different values, then the same value twice, for one person and shift.
    for n, value in enumerate(['CUCINA', 'SEGRETERIA', 'SEGRETERIA']):
        rows.append(dict(data.base(300 + n), turno='Notte', organizzazione='org 9', codicefiscale='CFDUP', cognome='Doppio',
                         nome='Turno', servizio=value, pernottamento=None))
    steps = load('preaccreditati', PREACCR, rows)
    steps += load('volontari', VOLUNTEERS, data.volunteers(30, people=30))
    steps += create('presenze', 'turno VARCHAR(250)')
    for width in (10, 30, 100):
        steps += [pivot(shifts[:width], 'servizio', order=True),
                  pivot(shifts[:width], 'pernottamento', registered=True),
                  pivot(shifts[:width], 'servizio', registered=True, order=True)]
    steps += [
        pivot(['Notte'], 'servizio', registered=True, where='Notte', order=True),
        pivot(["Sera dell'evento"], 'pernottamento', registered=True, where="Sera dell'evento"),
        pivot(['assente', 'x`y', 'due parole', ''], 'servizio', order=True),
        pivot(SHIFTS, 'servizio', where='nessuno'),
        pivot(SHIFTS, 'CASE WHEN pernottamento = \'S\' THEN 1 ELSE 0 END'),
        # A label repeated: two columns with the same name.
        pivot(['Notte', 'Notte'], 'servizio', order=True),
        'SELECT turno, COUNT(*), MIN(servizio), MAX(servizio) FROM preaccreditati GROUP BY turno ORDER BY turno',
        'SELECT DISTINCT turno FROM preaccreditati ORDER BY turno',
    ]
    return steps
