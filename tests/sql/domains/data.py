# SPDX-License-Identifier: LGPL-3.0-only
"""Synthetic datasets shaped like the worktables of a Camila application.

Every name, code and date is invented and comes from a fixed seed. The tables have the columns WorkTable adds to
each table (id, uuid, created, last_upd, ...) with the declared types it uses, and the values include what real
data has: NULL, empty strings, stray spaces, accents, apostrophes and duplicate business keys.
"""
import datetime
import random

ORGS = ['P.C. Alfa', 'P.C. Beta', "Gruppo dell'Olmo", 'Associazione Città Nuova', 'P.C. Gamma ', 'p.c. alfa', 'Nucleo Èpsilon']
PROVINCES = ['MI', 'PV', 'CR', 'BG', 'LO', '', None]
SERVICES = ['IN ATTESA DI SERVIZIO', 'CUCINA', 'SEGRETERIA', 'SALA RADIO', 'USCITA DEFINITIVA', 'RIPOSO - NON IN SERVIZIO', None]
SURNAMES = ['Rossi', 'Bianchi', "D'Angelo", 'Verdi', 'Esposito', 'De Luca', 'Nicolò', 'rossi', 'Ferrari ']
NAMES = ['Anna', 'Luca', 'Marco', 'Sara', 'Zoë', 'Andrea', 'anna', '']
SHIFTS = ['Turno A (08-14)', 'Turno B (14-20)', 'Notte', "Sera dell'evento", '01/05']


def q(value):
    """A SQL literal."""
    if value is None:
        return 'NULL'
    if isinstance(value, (int, float)):
        return repr(value)
    return "'" + value.replace("'", "''") + "'"


def meta_columns():
    return ('id INTEGER NOT NULL, uuid VARCHAR(36), created DATETIME, created_by VARCHAR(50), last_upd DATETIME, '
            'mod_num INTEGER, is_deleted VARCHAR(1), cf_bool_is_selected VARCHAR(1) DEFAULT \'n\'')


def create(table, columns):
    return [f'CREATE TABLE {table} ({meta_columns()}, {columns}, PRIMARY KEY (id))',
            f'CREATE INDEX {table}_uuid ON {table} (uuid)']


def insert(table, rows, batch=1):
    """INSERT statements for dicts that share their keys."""
    out = []
    names = ', '.join(rows[0]) if rows else ''
    for i in range(0, len(rows), batch):
        values = ', '.join('(' + ', '.join(q(v) for v in r.values()) + ')' for r in rows[i:i + batch])
        out.append(f'INSERT INTO {table} ({names}) VALUES {values}')
    return out


class Data:
    def __init__(self, seed):
        self.rng = random.Random(seed)

    def pick(self, items):
        return self.rng.choice(items)

    def maybe(self, value, missing=0.08, empty=0.04):
        r = self.rng.random()
        return None if r < missing else '' if r < missing + empty else value

    def date(self, start=datetime.date(2024, 2, 26), span=12):
        return (start + datetime.timedelta(days=self.rng.randrange(span))).isoformat()

    def stamp(self, start=datetime.date(2024, 2, 27), span=5):
        # Few distinct seconds, so that latest-record queries meet ties.
        return f'{self.date(start, span)} {self.rng.randrange(6, 22):02d}:{self.pick([0, 15, 30]):02d}:00'

    def base(self, i):
        return {'id': 100000 + i, 'uuid': f'{self.rng.getrandbits(64):016x}', 'created': self.stamp(),
                'created_by': self.pick(['op1', 'op2', None]), 'last_upd': self.stamp(), 'mod_num': self.rng.randrange(4),
                'is_deleted': self.pick([None, 'n', 'n', 'y'])}

    def codes(self, count):
        return [f'CF{i:04d}X' for i in range(count)]

    def plates(self, count):
        return [f'AB{i:03d}CD' for i in range(count)]

    def volunteers(self, n, people=None):
        codes = self.codes(people or max(3, n * 2 // 3))
        rows = []
        for i in range(n):
            start = self.date()
            end = (datetime.date.fromisoformat(start) + datetime.timedelta(days=self.rng.randrange(4))).isoformat()
            code = self.pick(codes)
            rows.append(dict(self.base(i), codicefiscale=self.maybe(code), cognome=self.pick(SURNAMES),
                             nome=self.pick(NAMES), organizzazione=self.maybe(self.pick(ORGS)),
                             provincia=self.pick(PROVINCES), servizio=self.pick(SERVICES),
                             datainizioattestato=self.maybe(start, 0.06, 0), datafineattestato=self.maybe(end, 0.06, 0),
                             numggbenlegge=self.pick([None, 0, 1, 2, 3]),
                             dataorauscitadefinitiva=self.pick([None, None, self.stamp()])))
        return rows

    def vehicles(self, n):
        plates = self.plates(max(3, n * 3 // 4))
        rows = []
        for i in range(n):
            start = self.date()
            end = (datetime.date.fromisoformat(start) + datetime.timedelta(days=self.rng.randrange(4))).isoformat()
            rows.append(dict(self.base(i), targa=self.maybe(self.pick(plates)), organizzazione=self.maybe(self.pick(ORGS)),
                             provincia=self.pick(PROVINCES), servizio=self.pick(SERVICES),
                             marca=self.pick(['Fiat', 'Iveco', "Land Rover", '']), modello=self.pick(['Ducato', 'Daily', None]),
                             datainizioattestato=start, datafineattestato=end,
                             kmallapartenza=self.pick([None, 0, 10, 120, 5000]), kmallarrivo=self.pick([None, 0, 5, 100, 4800])))
        return rows

    def movements(self, n, volunteers, vehicles):
        rows = []
        for i in range(n):
            if self.rng.random() < 0.6:
                v = self.pick(volunteers)
                kind, resource = 'VOLONTARIO', f"{v['cognome']} {v['nome']}"
            else:
                kind, resource = 'MEZZO', self.pick(vehicles)['targa']
                resource = None if resource is None else self.pick([resource, resource + ' ', ' ' + resource])
            rows.append(dict(self.base(i), tiporisorsa=kind, risorsa=self.maybe(resource, 0.05, 0.02),
                             da=self.pick(SERVICES), a=self.pick(SERVICES), dataora=self.stamp(),
                             gruppo=self.pick(['G1', 'G2', None])))
        return rows


VOLUNTEERS = ('codicefiscale VARCHAR(16), cognome VARCHAR(250), nome VARCHAR(250), organizzazione VARCHAR(250), '
              'provincia VARCHAR(250), servizio VARCHAR(250), datainizioattestato DATE, datafineattestato DATE, '
              'numggbenlegge INTEGER, dataorauscitadefinitiva DATETIME')
VEHICLES = ('targa VARCHAR(250), organizzazione VARCHAR(250), provincia VARCHAR(250), servizio VARCHAR(250), '
            'marca VARCHAR(250), modello VARCHAR(250), datainizioattestato DATE, datafineattestato DATE, '
            'kmallapartenza INTEGER, kmallarrivo INTEGER')
MOVEMENTS = ('tiporisorsa VARCHAR(250), risorsa VARCHAR(250), da VARCHAR(250), a VARCHAR(250), dataora DATETIME, '
             'gruppo VARCHAR(250)')


def load(table, columns, rows):
    return create(table, columns) + ['BEGIN', *insert(table, rows, 7), 'COMMIT']


def registry(data, volunteers=60, vehicles=25, movements=90):
    """The three tables most queries of a field secretariat read."""
    v = data.volunteers(volunteers)
    m = data.vehicles(vehicles)
    return (load('volontari', VOLUNTEERS, v) + load('mezzi', VEHICLES, m)
            + load('movimenti', MOVEMENTS, data.movements(movements, v, m)))
