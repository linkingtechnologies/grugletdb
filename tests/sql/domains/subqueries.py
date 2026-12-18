# SPDX-License-Identifier: LGPL-3.0-only
"""Subqueries and anti-joins: NOT IN with NULLs, EXISTS and scalar subqueries in expressions."""
from .data import Data, registry, create

FULL_NAME = "cognome || ' ' || nome"


def script(data: Data):
    left = ('SELECT id, {key}, organizzazione FROM {table} WHERE servizio = \'USCITA DEFINITIVA\' AND {when} '
            'AND ({key}) NOT IN (SELECT {inner} FROM movimenti WHERE a = \'USCITA DEFINITIVA\' AND tiporisorsa = {kind}) '
            'ORDER BY id')
    steps = registry(data, 90, 40, 160)
    steps += create('nessuno', 'organizzazione VARCHAR(250), codicefiscale VARCHAR(16)')
    steps += [
        "SELECT targa, organizzazione FROM mezzi WHERE organizzazione NOT IN (SELECT DISTINCT organizzazione FROM volontari) ORDER BY id",
        "SELECT targa, organizzazione FROM mezzi WHERE organizzazione NOT IN (SELECT organizzazione FROM volontari WHERE organizzazione IS NOT NULL) ORDER BY id",
        "SELECT targa FROM mezzi WHERE organizzazione IN (SELECT organizzazione FROM volontari WHERE provincia = 'MI') ORDER BY id",
        left.format(key=FULL_NAME, table='volontari', when='dataorauscitadefinitiva IS NOT NULL', inner='risorsa', kind="'VOLONTARIO'"),
        left.format(key=FULL_NAME, table='volontari', when='1', inner='risorsa', kind="'VOLONTARIO'"),
        left.format(key='targa', table='mezzi', when='1', inner='TRIM(risorsa)', kind="'MEZZO'"),
        left.format(key='targa', table='mezzi', when='1', inner='DISTINCT TRIM(risorsa)', kind="'MEZZO'"),
        "SELECT COUNT(*) FROM mezzi WHERE targa NOT IN (SELECT TRIM(risorsa) FROM movimenti WHERE risorsa IS NOT NULL)",
        f"SELECT {FULL_NAME} AS n, {FULL_NAME} IN (SELECT risorsa FROM movimenti) AS dentro, {FULL_NAME} NOT IN (SELECT risorsa FROM movimenti) AS fuori FROM volontari ORDER BY id",
        # NULL on either side, empty and duplicate subquery results.
        'SELECT 1 IN (SELECT organizzazione FROM nessuno), NULL IN (SELECT organizzazione FROM nessuno), NULL NOT IN (SELECT organizzazione FROM nessuno)',
        "SELECT 'x' NOT IN (SELECT NULL), 'x' IN (SELECT NULL), NULL IN (SELECT 'x'), 'x' NOT IN (SELECT 'x' UNION ALL SELECT NULL)",
        'SELECT COUNT(*) FROM volontari WHERE organizzazione NOT IN (SELECT organizzazione FROM nessuno)',
        'SELECT COUNT(*) FROM volontari WHERE organizzazione NOT IN (SELECT organizzazione FROM volontari)',
        "SELECT id, CASE WHEN EXISTS (SELECT 1 FROM movimenti WHERE movimenti.risorsa = volontari.cognome || ' ' || volontari.nome) THEN 'MOSSO' ELSE 'FERMO' END AS stato FROM volontari ORDER BY id",
        'SELECT targa, EXISTS (SELECT 1 FROM movimenti m WHERE TRIM(m.risorsa) = mezzi.targa AND m.a = mezzi.servizio) AS coerente FROM mezzi ORDER BY id',
        'SELECT targa, NOT EXISTS (SELECT 1 FROM nessuno WHERE nessuno.codicefiscale = mezzi.targa) AS libero FROM mezzi ORDER BY id LIMIT 5',
        "SELECT id, CASE WHEN (SELECT COUNT(*) FROM movimenti WHERE TRIM(risorsa) = targa) > 2 THEN 'MOLTO' WHEN (SELECT COUNT(*) FROM movimenti WHERE TRIM(risorsa) = targa) > 0 THEN 'POCO' ELSE 'MAI' END AS uso FROM mezzi ORDER BY id",
        'SELECT id, (SELECT a FROM movimenti WHERE TRIM(risorsa) = mezzi.targa ORDER BY dataora DESC, id DESC LIMIT 1) AS ultima FROM mezzi ORDER BY id',
        'SELECT id, (SELECT organizzazione FROM nessuno) AS vuoto, CASE WHEN (SELECT 1 FROM nessuno) THEN 1 ELSE 0 END FROM mezzi ORDER BY id LIMIT 3',
        "SELECT COUNT(DISTINCT risorsa) FROM movimenti WHERE tiporisorsa = 'VOLONTARIO' AND da = 'IN ATTESA DI SERVIZIO' AND dataora < '2024-03-01 12:00:00' AND risorsa NOT IN (SELECT risorsa FROM movimenti WHERE tiporisorsa = 'VOLONTARIO' AND a = 'USCITA DEFINITIVA' AND dataora < '2024-03-01 12:00:00')",
        "SELECT COUNT(DISTINCT risorsa), COUNT(*) FROM movimenti WHERE DATE(dataora) = '2024-02-29' AND risorsa NOT IN (SELECT risorsa FROM movimenti WHERE DATE(dataora) < '2024-02-29' AND risorsa IS NOT NULL)",
        'SELECT organizzazione, COUNT(*) FROM volontari v WHERE codicefiscale IN (SELECT codicefiscale FROM volontari GROUP BY codicefiscale HAVING COUNT(*) > 1) GROUP BY organizzazione ORDER BY organizzazione',
        'SELECT organizzazione, (SELECT COUNT(*) FROM mezzi m WHERE m.organizzazione = v.organizzazione) AS mezzi, COUNT(DISTINCT codicefiscale) FROM volontari v GROUP BY organizzazione ORDER BY organizzazione',
    ]
    return steps
