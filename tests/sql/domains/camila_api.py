# SPDX-License-Identifier: LGPL-3.0-only
"""Synthetic Camila API SQL patterns, not a copy of the GPL application."""
from .data import Data
from .metadata import TABLES, COLUMNS, PRIMARY, FOREIGN


def script(data: Data):
    table = 'app_worktable_demo'
    steps = [
        'CREATE TABLE teams(id INTEGER PRIMARY KEY, name TEXT)',
        "INSERT INTO teams VALUES(1,'Alpha'),(2,'Beta')",
        f'CREATE TABLE {table}(id INTEGER PRIMARY KEY, uuid VARCHAR(36) UNIQUE, team_id INTEGER REFERENCES teams(id), '
        'owner TEXT, status TEXT, note TEXT, created DATETIME, created_by TEXT, last_upd DATETIME, last_upd_by TEXT, mod_num INTEGER, is_deleted TEXT)',
        f'CREATE INDEX wt_owner_status ON {table}(owner,status)',
        f'CREATE INDEX wt_team ON {table}(team_id)',
        'CREATE TABLE app_worktableseq(id INTEGER)',
        'INSERT INTO app_worktableseq VALUES(100039)',
    ]
    uuids = [f'{data.rng.getrandbits(128):032x}' for _ in range(40)]
    uuids = [f'{u[:8]}-{u[8:12]}-{u[12:16]}-{u[16:20]}-{u[20:]}' for u in uuids]
    for i, uid in enumerate(uuids):
        steps.append([f'INSERT INTO {table} VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                      [100000+i, uid, 1+i%2, 'groupA' if i%2==0 else 'groupB',
                       data.pick(['open','closed',None]), data.pick(['alpha','Beta','',None]),
                       '2026-01-01 10:00:00','API','2026-01-01 10:00:00','API',0,'y' if i%7==0 else None]])
    steps += [
        'SELECT 1 AS "TABLE_NAME", 2 AS "Column_Name", 3 AS "lower_case"',
        [TABLES, ['']],
        [COLUMNS, [table,'']],
        [PRIMARY, [table,'']],
        [FOREIGN, [table,'']],
        [f'SELECT "id","uuid","note" FROM "{table}" WHERE "uuid" = ?', [uuids[2]]],
        [f'SELECT "id","uuid","note" FROM "{table}" WHERE "uuid" IN (?,?,?)', [uuids[2],uuids[4],uuids[5]]],
        [f'SELECT "id","uuid" FROM "{table}" WHERE "id" IN (?,?)', ['100002','100004']],
        [f'SELECT "id","uuid" FROM "{table}" WHERE "uuid" = ? AND "owner" = ?', [uuids[2],'groupB']],
        [f'SELECT COUNT(*) FROM "{table}" WHERE ("status" = ? OR "status" IS NULL) AND owner = \'groupA\' AND is_deleted IS NULL', ['open']],
        [f'SELECT "id","uuid","status" FROM "{table}" WHERE ("status" = ? OR "status" IS NULL) AND owner = \'groupA\' AND is_deleted IS NULL ORDER BY "id" DESC LIMIT 10 OFFSET 1', ['open']],
        [f'SELECT DISTINCT "status" FROM "{table}" WHERE "owner" = ? ORDER BY "status" LIMIT 10 OFFSET 0', ['groupA']],
        [f'SELECT DISTINCT "team_id","status" FROM "{table}" WHERE "owner" = ? ORDER BY "team_id","status"', ['groupA']],
        [f'UPDATE "{table}" SET "note"=?,"last_upd"=?,"last_upd_by"=? WHERE "uuid"=? AND "owner"=?',
         ['changed','2026-01-02 12:00:00','API',uuids[2],'groupA']],
        [f'UPDATE "{table}" SET "mod_num"="mod_num"+? WHERE "uuid"=?', ['1',uuids[2]]],
        [f'DELETE FROM "{table}" WHERE "uuid"=? AND "owner"=?', [uuids[4],'groupB']],
        [f'SELECT id,note,mod_num,last_upd FROM {table} WHERE uuid=?', [uuids[2]]],
        # SQL shape of a sequence update inside the same batch transaction.
        # The actual GrugletDB route calls ADOdb GenID, qualified separately.
        'BEGIN',
        'UPDATE app_worktableseq SET id=id+1',
        'SELECT id FROM app_worktableseq',
        [f'INSERT INTO {table}(id,uuid,team_id,owner,created_by,mod_num) VALUES(?,?,?,?,?,?)',
         [100040,'new-uuid',1,'groupA','API',0]],
        [f'INSERT INTO {table}(id,uuid,team_id,owner) VALUES(?,?,?,?)', [100041,uuids[2],1,'groupA']],
        'ROLLBACK',
        'SELECT id FROM app_worktableseq',
        [f'SELECT id FROM {table} WHERE id=?', [100040]],
        'BEGIN',
        'UPDATE app_worktableseq SET id=id+1',
        [f'INSERT INTO {table}(id,uuid,team_id,owner,created_by,mod_num) VALUES(?,?,?,?,?,?)',
         [100040,'new-uuid',1,'groupA','API',0]],
        'COMMIT',
        'SELECT id FROM app_worktableseq',
        [f'SELECT id,uuid,created_by,mod_num FROM {table} WHERE id=?', [100040]],
    ]
    return steps
