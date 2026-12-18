# SPDX-License-Identifier: LGPL-3.0-only
"""Synthetic source-informed edge cases from Camila and Segreteria Campo."""
from .data import Data


def script(data: Data):
    return [
        'CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT NOT NULL, enabled INTEGER)',
        'CREATE INDEX users_name ON users(username)',
        'INSERT INTO users VALUES(1,\'Demo.User\',1),(2,\'other\',0),(3,\'third\',1)',
        ['SELECT id, username FROM users WHERE UPPER(username) = UPPER(?)', ['demo.user']],
        ['UPDATE users SET enabled=? WHERE UPPER(username)=UPPER(?)', [0, 'DEMO.USER']],
        ['DELETE FROM users WHERE UPPER(username)=UPPER(?)', ['OTHER']],
        'SELECT id,username,enabled FROM users ORDER BY id',
        'CREATE TABLE preaccreditati(id INTEGER PRIMARY KEY, organizzazione TEXT, provincia TEXT, cod_org TEXT)',
        ['INSERT INTO preaccreditati VALUES(?,?,?,?)', [1, '  ORG ALFA  ', 'AA', 'ORG001']],
        ['INSERT INTO preaccreditati VALUES(?,?,?,?)', [2, '  ORG ALFA  ', 'AA', 'ORG001']],
        ['INSERT INTO preaccreditati VALUES(?,?,?,?)', [3, 'ORG BETA & 2', 'BB', 'ORG002']],
        ['INSERT INTO preaccreditati VALUES(?,?,?,?)', [4, '', None, None]],
        ['INSERT INTO preaccreditati VALUES(?,?,?,?)', [5, None, None, None]],
        # Reduced, original fixture inspired by the organization-code endpoint:
        # retains DISTINCT, derived table, scalar string functions and arithmetic.
        """SELECT DISTINCT organizzazione,
           (LENGTH(u)*7919 + INSTR(r,SUBSTR(u,1,1))*101
           + INSTR(r,SUBSTR(u,LENGTH(u),1))*601 + 888) % 2147483629 AS code
           FROM (SELECT organizzazione, UPPER(TRIM(COALESCE(organizzazione,''))) AS u,
           ' ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.-&/' AS r
           FROM preaccreditati WHERE id IS NOT NULL) AS t""",
        'SELECT DISTINCT organizzazione,provincia,cod_org FROM preaccreditati WHERE id IS NOT NULL',
        'CREATE TABLE comms(id INTEGER PRIMARY KEY, update_id TEXT UNIQUE, message_id TEXT, chat_id TEXT, body TEXT, kind TEXT)',
        ['INSERT INTO comms VALUES(?,?,?,?,?,?)', [1,'u1','m1','c1','prima','message']],
        ['INSERT INTO comms VALUES(?,?,?,?,?,?)', [2,'u2','m1','c2','altra chat','message']],
        ['SELECT id FROM comms WHERE update_id=?', ['u1']],
        ['UPDATE comms SET body=?,kind=? WHERE message_id=? AND chat_id=?', ['corretta','edited_message','m1','c1']],
        ['INSERT INTO comms VALUES(?,?,?,?,?,?)', [3,'u1','m2','c1','duplicato','message']],
        'SELECT id,update_id,message_id,chat_id,body,kind FROM comms ORDER BY id',
        'CREATE TABLE sheet(id INTEGER PRIMARY KEY, uuid TEXT UNIQUE, is_deleted TEXT, mod_num INTEGER, note TEXT)',
        ['INSERT INTO sheet VALUES(?,?,?,?,?)', [1,'uuid1',None,None,'originale']],
        ['INSERT INTO sheet VALUES(?,?,?,?,?)', [2,'uuid2',None,0,'secondo']],
        ['UPDATE sheet SET note=?, mod_num=IFNULL(mod_num,0)+1 WHERE uuid=? AND is_deleted IS NULL', ["l'aggiornamento",'uuid1']],
        ['UPDATE sheet SET is_deleted=?, mod_num=IFNULL(mod_num,0)+1 WHERE id=?', ['y',2]],
        ['SELECT id,note,mod_num FROM sheet WHERE is_deleted IS NULL ORDER BY id LIMIT ? OFFSET ?', [10,0]],
        ['SELECT id FROM sheet WHERE uuid=? LIMIT 1', ['uuid1']],
        'SELECT COUNT(*) FROM sheet WHERE is_deleted IS NULL',
    ]
