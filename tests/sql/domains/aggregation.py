# SPDX-License-Identifier: LGPL-3.0-only
"""Aggregations and reports: grouping by several keys, expressions and aliases, duplicate detection."""
from .data import Data, registry, create


def script(data: Data):
    steps = registry(data, 120, 60, 100)
    steps += create('vuota', 'provincia VARCHAR(250), n INTEGER')
    steps += [
        'SELECT provincia, organizzazione, COUNT(DISTINCT codicefiscale), COUNT(codicefiscale), COUNT(*) FROM volontari GROUP BY provincia, organizzazione ORDER BY provincia, organizzazione',
        'SELECT provincia AS PROVINCIA, COUNT(DISTINCT organizzazione) AS \'NUM. ORGANIZZAZIONI\' FROM volontari GROUP BY PROVINCIA ORDER BY PROVINCIA',
        "SELECT codicefiscale AS CF, datainizioattestato AS 'DATA INIZIO ATTESTATO', count(*) AS TOTALE FROM volontari WHERE codicefiscale IS NOT NULL AND codicefiscale <> '' GROUP BY codicefiscale, datainizioattestato HAVING count(*) > 1 ORDER BY 1, 2",
        "SELECT targa AS TARGA, count(*) AS TOTALE FROM mezzi WHERE targa IS NOT NULL AND targa <> '' GROUP BY targa, datainizioattestato HAVING count(*) > 1 ORDER BY 1, 2",
        "SELECT LOWER(TRIM(cognome)) AS c, LOWER(nome) AS n, COUNT(*) AS t FROM volontari GROUP BY c, n HAVING t > 1 ORDER BY t DESC, c, n",
        'SELECT provincia, sum(IFNULL(kmallapartenza, 0) - IFNULL(kmallarrivo, 0)) AS TOTALE FROM mezzi GROUP BY provincia ORDER BY provincia',
        'SELECT provincia, SUM(IFNULL(numggbenlegge, 0)) AS TOTALE, SUM(numggbenlegge), TOTAL(numggbenlegge), AVG(numggbenlegge), MIN(numggbenlegge), MAX(numggbenlegge) FROM volontari GROUP BY provincia ORDER BY provincia',
        'SELECT marca, SUM(kmallarrivo - kmallapartenza), SUM(kmallarrivo) - SUM(kmallapartenza), SUM(kmallarrivo * 2 + 1) / COUNT(*), AVG(kmallarrivo / 3), MAX(ABS(kmallarrivo - kmallapartenza)) FROM mezzi GROUP BY marca ORDER BY marca',
        "SELECT CASE WHEN servizio IS NULL THEN 'senza' WHEN servizio LIKE '%NON IN SERVIZIO%' THEN 'fermo' WHEN servizio = 'USCITA DEFINITIVA' THEN 'uscito' ELSE 'attivo' END AS stato, COUNT(*) FROM volontari GROUP BY stato ORDER BY stato",
        "SELECT servizio, count(*) AS TOTALE FROM volontari WHERE servizio <> 'USCITA DEFINITIVA' AND servizio NOT LIKE '%NON IN SERVIZIO%' GROUP BY servizio ORDER BY servizio",
        "SELECT strftime('%d/%m', DATE(created, '+1 day')) AS g, COUNT(*), COUNT(DISTINCT strftime('%H', created)) FROM movimenti GROUP BY g ORDER BY g",
        "SELECT strftime('%Y-%m-%d %H', dataora) AS ora, tiporisorsa, COUNT(*) FROM movimenti GROUP BY ora, tiporisorsa ORDER BY ora, tiporisorsa",
        'SELECT organizzazione AS o, COUNT(*) AS t FROM volontari GROUP BY o ORDER BY t DESC, o',
        'SELECT UPPER(TRIM(organizzazione)) AS o, COUNT(*) AS t, COUNT(DISTINCT organizzazione) FROM volontari GROUP BY o ORDER BY t, o',
        'SELECT organizzazione, COUNT(*) FROM volontari GROUP BY organizzazione HAVING COUNT(DISTINCT provincia) > 3 AND SUM(numggbenlegge) IS NOT NULL ORDER BY organizzazione',
        "SELECT organizzazione, group_concat(DISTINCT provincia) FROM volontari WHERE provincia = 'MI' GROUP BY organizzazione ORDER BY organizzazione",
        # Nothing matches: an aggregate still returns a row, a grouped one none.
        'SELECT COUNT(*), COUNT(n), COUNT(DISTINCT n), SUM(n), TOTAL(n), AVG(n), MIN(n), MAX(n), group_concat(n) FROM vuota',
        'SELECT provincia, COUNT(*) FROM vuota GROUP BY provincia',
        "SELECT COUNT(*), SUM(numggbenlegge), MAX(cognome) FROM volontari WHERE provincia = 'ZZ'",
        "SELECT IFNULL(SUM(numggbenlegge), 0), COALESCE(MAX(created), 'mai') FROM volontari WHERE 0",
        # One large group, then as many groups as rows.
        "SELECT 'tutti' AS k, COUNT(*), COUNT(DISTINCT uuid) FROM movimenti GROUP BY k",
        'SELECT uuid, COUNT(*), MIN(dataora) FROM movimenti GROUP BY uuid ORDER BY uuid',
        'SELECT COUNT(*) FROM (SELECT uuid, dataora FROM movimenti GROUP BY uuid, dataora)',
    ]
    return steps
