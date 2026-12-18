# SPDX-License-Identifier: LGPL-3.0-only
"""Recursive CTEs that build a calendar, and temporal queries over it."""
from .data import Data, VOLUNTEERS, create, insert, load


def calendar(table):
    return (f"WITH RECURSIVE calendario(giorno) AS ( SELECT MIN(DATE(datainizioattestato)) FROM {table} "
            f"UNION ALL SELECT DATE(giorno, '+1 day') FROM calendario "
            f"WHERE giorno < (SELECT MAX(DATE(datafineattestato)) FROM {table}) ) ")


def reports(table):
    interval = (f'JOIN {table} ON DATE(datainizioattestato) <= giorno AND DATE(datafineattestato) >= giorno '
                'GROUP BY giorno ORDER BY giorno')
    return [
        calendar(table) + 'SELECT giorno FROM calendario',
        calendar(table) + f"SELECT strftime('%d/%m', giorno) AS 'DATA', COUNT(*) AS 'ACCREDITATI' FROM calendario {interval}",
        calendar(table) + f"SELECT strftime('%d/%m', giorno) AS 'DATA', COUNT(DISTINCT codicefiscale) AS 'UNICI' FROM calendario {interval}",
        calendar(table) + f"SELECT giorno, COUNT({table}.id) AS n, MIN(DATE(datainizioattestato)), MAX(DATE(datafineattestato, '+1 day')) "
                          f'FROM calendario LEFT JOIN {table} ON giorno BETWEEN DATE(datainizioattestato) AND DATE(datafineattestato) '
                          'GROUP BY giorno ORDER BY giorno',
    ]


def script(data: Data):
    steps = []
    # Data around a leap day, then a year boundary; a row without dates and one that ends before it starts.
    periods = [('2024-02-27', '2024-03-02'), ('2024-02-29', '2024-02-29'), ('2024-02-28', '2024-03-01'),
               (None, '2024-03-03'), ('2024-03-01', None), (None, None), ('2024-03-02', '2024-03-01')]
    boundary = [('2023-12-29 23:59:59', '2024-01-02 00:00:00'), ('2023-12-31', '2024-01-01'), ('2024-01-01', '2024-01-01')]
    for name, rows in (('bisestile', periods), ('capodanno', boundary), ('vuota', []), ('senzadate', [(None, None)] * 3)):
        steps += create(name, VOLUNTEERS)
        steps += insert(name, [dict(data.base(i), codicefiscale=f'CF{i % 3}', datainizioattestato=a, datafineattestato=b)
                               for i, (a, b) in enumerate(rows)])
        steps += reports(name)
    rows = data.volunteers(80)
    steps += load('volontari', VOLUNTEERS, rows) + reports('volontari')
    steps += [
        "SELECT DATE('2024-02-28', '+1 day'), DATE('2023-02-28', '+1 day'), DATE('2023-12-31', '+1 day'), DATE(NULL, '+1 day')",
        "SELECT DATE('2024-01-31', '+1 month'), DATE('2024-02-29', '+1 year'), DATE('2024-03-31', '-1 month'), DATE('2024-03-01', '-1 day')",
        "SELECT strftime('%d/%m/%Y %H:%M:%S %j %w %W', '2024-12-31 23:59:59'), strftime('%d/%m', ''), strftime('%d/%m', 'n/a')",
        'SELECT STRFTIME(\'%Y-%m\', MIN(DATE(datainizioattestato))), STRFTIME(\'%Y-%m\', MAX(DATE(datafineattestato))) FROM volontari',
        "SELECT DATE(MIN(created)), DATE(MAX(created), '+1 day', 'start of month'), julianday(MAX(created)) - julianday(MIN(created)) FROM volontari",
        "SELECT STRFTIME('%d/%m', DATE(MIN(DATE(datainizioattestato)), '+1 day')) FROM volontari GROUP BY organizzazione ORDER BY 1",
        "SELECT CAST(strftime('%d', created) AS INTEGER) || '/' || CAST(strftime('%m', created) AS INTEGER) AS g, COUNT(*) FROM volontari GROUP BY g ORDER BY g",
        "WITH y(n) AS (SELECT CAST(strftime('%Y', '2024-06-01') AS INTEGER)) SELECT CASE WHEN id % 90 >= (SELECT n FROM y) - 2000 THEN 'a' ELSE 'b' END AS fascia, COUNT(*) FROM volontari GROUP BY fascia ORDER BY fascia",
        "WITH RECURSIVE r(g, n) AS (SELECT DATE('2023-12-25'), 1 UNION ALL SELECT DATE(g, '+1 day'), n + 1 FROM r WHERE n < 75) SELECT COUNT(*), MIN(g), MAX(g), SUM(n) FROM r",
        "WITH RECURSIVE r(g) AS (SELECT DATE('2024-03-05') UNION ALL SELECT DATE(g, '-1 day') FROM r WHERE g > '2024-02-27' LIMIT 20) SELECT g FROM r",
    ]
    return steps
