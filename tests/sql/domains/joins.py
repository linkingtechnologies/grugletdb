# SPDX-License-Identifier: LGPL-3.0-only
"""Joins: outer joins with aggregation, derived tables, computed and inequality conditions."""
from .data import Data, registry, create, insert, q

FULL = "v.cognome || ' ' || v.nome"


def script(data: Data):
    steps = registry(data, 50, 20, 80)
    steps += create('strutture', 'n INTEGER, tipologia VARCHAR(250), postimax INTEGER')
    steps += create('ospiti', 'tenda VARCHAR(250), cognome VARCHAR(250)')
    steps += insert('strutture', [dict(data.base(i), n=i + 1, tipologia=data.pick(['TENDA OSPITI', 'TENDA OSPITI', 'CUCINA']),
                                       postimax=data.pick([6, 8, None])) for i in range(9)])
    # The tent number is stored as text, and some guests have none or one that does not exist.
    steps += insert('ospiti', [dict(data.base(i), tenda=data.pick(['1', '2', '2', '3', '5', ' 3', '99', '', None]),
                                    cognome=f'ospite {i}') for i in range(30)])
    steps += ['CREATE TABLE a(k INTEGER, x TEXT)', 'CREATE TABLE b(k INTEGER, y TEXT)', 'CREATE TABLE c(k INTEGER, z TEXT)',
              "INSERT INTO a VALUES (1,'a1'),(1,'a2'),(2,'a3'),(NULL,'a4'),(4,'a5')",
              "INSERT INTO b VALUES (1,'b1'),(1,'b2'),(NULL,'b3'),(3,'b4'),(4,NULL)",
              "INSERT INTO c VALUES (1,'c1'),(4,'c2'),(4,'c3'),(NULL,'c4')"]
    tents = ('FROM strutture s LEFT OUTER JOIN ospiti o ON o.tenda = s.n WHERE s.tipologia = \'TENDA OSPITI\' '
             'GROUP BY s.n, s.postimax ORDER BY s.n')
    steps += [
        f'SELECT s.n, COUNT(o.tenda) AS totale, COUNT(*), COUNT(o.cognome), s.postimax - COUNT(o.id) AS liberi {tents}',
        f'SELECT s.n, s.postimax AS totale {tents}',
        'SELECT s.n, o.cognome FROM strutture s LEFT JOIN ospiti o ON o.tenda = s.n ORDER BY s.n, o.id',
        'SELECT s.n FROM strutture s LEFT JOIN ospiti o ON o.tenda = s.n WHERE o.id IS NULL ORDER BY s.n',
        "SELECT s.n, o.cognome FROM strutture s LEFT JOIN ospiti o ON o.tenda = s.n WHERE o.cognome LIKE '%1%' ORDER BY s.n, o.id",
        "SELECT s.n, o.cognome FROM strutture s LEFT JOIN ospiti o ON o.tenda = s.n AND o.cognome LIKE '%1%' ORDER BY s.n, o.id",
        "SELECT r.risorsa, COUNT(*) FROM (SELECT risorsa FROM movimenti WHERE tiporisorsa = 'VOLONTARIO' GROUP BY risorsa) AS r JOIN movimenti m ON m.risorsa = r.risorsa GROUP BY r.risorsa ORDER BY r.risorsa",
        f"SELECT v.organizzazione, COUNT(*) FROM (SELECT risorsa FROM movimenti WHERE a LIKE '%CUCINA%' GROUP BY risorsa) AS t INNER JOIN volontari v ON {FULL} = t.risorsa GROUP BY v.organizzazione ORDER BY v.organizzazione",
        f'SELECT v.id, m.id FROM volontari v JOIN movimenti m ON m.risorsa = {FULL} ORDER BY v.id, m.id',
        'SELECT z.id, m.id FROM mezzi z JOIN movimenti m ON TRIM(m.risorsa) = z.targa ORDER BY z.id, m.id',
        'SELECT z.id, m.id FROM mezzi z JOIN movimenti m ON UPPER(TRIM(m.risorsa)) = UPPER(z.targa) AND LENGTH(m.risorsa) > 7 ORDER BY z.id, m.id',
        'SELECT v.id, z.id FROM volontari v JOIN mezzi z ON v.datainizioattestato <= z.datafineattestato AND v.datafineattestato >= z.datainizioattestato AND v.organizzazione = z.organizzazione ORDER BY v.id, z.id',
        'SELECT COUNT(*), COUNT(m.id) FROM volontari v LEFT JOIN movimenti m ON m.dataora > v.created AND m.dataora <= v.last_upd',
        'SELECT a.x, b.y FROM a JOIN b ON a.k = b.k ORDER BY a.x, b.y',
        'SELECT a.x, b.y FROM a LEFT JOIN b ON a.k = b.k ORDER BY a.x, b.y',
        'SELECT b.y, a.x FROM b LEFT JOIN a ON a.k = b.k ORDER BY b.y, a.x',
        'SELECT a.x, b.y, c.z FROM a JOIN b ON a.k = b.k JOIN c ON c.k = b.k ORDER BY a.x, b.y, c.z',
        'SELECT a.k, COUNT(*), COUNT(b.y), COUNT(c.z), COUNT(DISTINCT b.y) FROM a LEFT JOIN b ON a.k = b.k LEFT JOIN c ON c.k = a.k GROUP BY a.k ORDER BY a.k',
        'SELECT a.x, b.y FROM a JOIN b ON a.k IS b.k ORDER BY a.x, b.y',
        "SELECT a.x, b.y FROM a JOIN b ON a.x || '-' || a.k = 'a' || SUBSTR(b.y, 2) || '-' || b.k ORDER BY a.x, b.y",
        'SELECT a.x, c.z FROM a CROSS JOIN c WHERE a.k = c.k OR (a.k IS NULL AND c.k IS NULL) ORDER BY a.x, c.z',
        'SELECT v.organizzazione, COUNT(DISTINCT v.codicefiscale), COUNT(DISTINCT z.targa), COUNT(DISTINCT m.id) FROM volontari v LEFT JOIN mezzi z ON z.organizzazione = v.organizzazione LEFT JOIN movimenti m ON TRIM(m.risorsa) = z.targa GROUP BY v.organizzazione ORDER BY v.organizzazione',
        'SELECT * FROM a LEFT JOIN b ON a.k = b.k ORDER BY a.x, b.y',
    ]
    return steps
