# SPDX-License-Identifier: LGPL-3.0-only
"""Compound queries: counters stacked with UNION and timelines gathered from different tables."""
from .data import Data, registry, create, insert

GUESTS = 'allettato VARCHAR(1), incinta VARCHAR(1), disabile VARCHAR(1), nucleofamiliare VARCHAR(250)'


def counters(table):
    one = f"SELECT {{}}, count(*) AS 'TOT.' FROM {table}"
    parts = [one.format("'TOTALE OSPITI'"),
             one.format("'OSPITI ALLETTATI'") + " WHERE allettato='S'",
             one.format("'OSPITI INCINTA'") + " WHERE incinta='S'",
             one.format("'OSPITI DISABILI'") + " WHERE disabile='S'",
             f"SELECT 'NUCLEI FAMILIARI', count(DISTINCT nucleofamiliare) AS 'TOT.' FROM {table} "
             "WHERE (nucleofamiliare<>'' AND nucleofamiliare IS NOT NULL)"]
    return ' UNION '.join(parts)


def timeline(tail):
    return ("SELECT dataora AS TS, CAST(strftime('%d', dataora) AS INTEGER) || '/' || CAST(strftime('%m', dataora) AS INTEGER) "
            "|| ' ' || strftime('%H:%M', dataora) AS 'Data/ora', 'SEGRETERIA' AS 'Funzione', descrizione AS 'Descrizione' FROM brogliaccio "
            "UNION SELECT dataora, CAST(strftime('%d', dataora) AS INTEGER) || '/' || CAST(strftime('%m', dataora) AS INTEGER) "
            "|| ' ' || strftime('%H:%M', dataora), 'SALA RADIO', chiamante || ' -> ' || chiamato || ': ' || messaggio FROM radio "
            + tail)


def script(data: Data):
    steps = registry(data, 30, 15, 30)
    steps += create('ospiti', GUESTS) + create('nessuno', GUESTS)
    steps += insert('ospiti', [dict(data.base(i), allettato=data.pick(['S', 'N', None]), incinta=data.pick(['S', 'N', 'N']),
                                    disabile=data.pick(['S', 'N']), nucleofamiliare=data.pick(['F1', 'F2', 'F3', '', None]))
                               for i in range(25)])
    steps += create('brogliaccio', 'dataora DATETIME, descrizione TEXT')
    steps += create('radio', 'dataora DATETIME, chiamante VARCHAR(250), chiamato VARCHAR(250), messaggio TEXT')
    steps += insert('brogliaccio', [dict(data.base(i), dataora=data.pick([data.stamp(), '2024-03-01 10:00:00', None]),
                                         descrizione=data.pick(['arrivo', "arrivo dell'autobotte", 'più tardi\nseconda riga', None]))
                                    for i in range(14)])
    steps += insert('radio', [dict(data.base(i), dataora=data.pick([data.stamp(), '2024-03-01 10:00:00']),
                                   chiamante=data.pick(['Sala', 'Squadra 1', None]), chiamato=data.pick(['Sala', 'Campo']),
                                   messaggio=data.pick(['ricevuto', '', 'così com\'è'])) for i in range(14)])
    steps += [
        counters('ospiti'),
        counters('nessuno'),
        counters('ospiti') + ' ORDER BY 1',
        counters('ospiti').replace('UNION', 'UNION ALL') + " ORDER BY 'TOT.', 1",
        timeline(''),
        timeline('ORDER BY TS, 3, 4'),
        timeline("ORDER BY 'Data/ora'"),
        timeline('ORDER BY TS DESC, Funzione, Descrizione LIMIT 7 OFFSET 2'),
        "SELECT organizzazione, targa AS cosa FROM mezzi UNION SELECT organizzazione, cognome || ' ' || nome FROM volontari ORDER BY cosa, organizzazione",
        "SELECT 'mezzo' AS tipo, targa AS chiave, kmallarrivo AS valore FROM mezzi UNION ALL SELECT 'volontario', codicefiscale, numggbenlegge FROM volontari ORDER BY tipo, chiave, valore",
        'SELECT provincia FROM volontari UNION SELECT provincia FROM mezzi ORDER BY provincia',
        'SELECT provincia FROM volontari INTERSECT SELECT provincia FROM mezzi ORDER BY provincia',
        'SELECT organizzazione FROM volontari EXCEPT SELECT organizzazione FROM mezzi ORDER BY organizzazione',
        'SELECT organizzazione AS o FROM volontari UNION SELECT organizzazione FROM mezzi ORDER BY o DESC',
        'SELECT CAST(numggbenlegge AS TEXT) AS v FROM volontari UNION SELECT numggbenlegge FROM volontari ORDER BY v',
        "SELECT 1 AS v UNION SELECT 1.0 UNION SELECT '1' UNION SELECT NULL UNION SELECT NULL UNION SELECT '' ORDER BY v",
        "SELECT CAST(kmallarrivo AS REAL) AS v FROM mezzi UNION SELECT kmallapartenza FROM mezzi ORDER BY v",
        "SELECT strftime('%Y', datainizioattestato) AS anno, CAST(strftime('%d', datainizioattestato) AS INTEGER) FROM mezzi UNION SELECT strftime('%Y', created), CAST(id AS TEXT) || '' FROM volontari ORDER BY 1, 2",
        "SELECT 'volontari' AS t, COUNT(*) AS n, MAX(last_upd) FROM volontari UNION ALL SELECT 'mezzi', COUNT(*), MAX(last_upd) FROM mezzi UNION ALL SELECT 'movimenti', COUNT(*), MAX(last_upd) FROM movimenti ORDER BY n DESC, t",
    ]
    return steps
