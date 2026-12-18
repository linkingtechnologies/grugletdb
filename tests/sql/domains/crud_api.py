# SPDX-License-Identifier: LGPL-3.0-only
"""Synthetic SQL shapes from the audited PHP-CRUD-API SQLite path."""
from .data import Data


def script(data: Data):
    steps = [
        'CREATE TABLE org(id INTEGER PRIMARY KEY, name TEXT NOT NULL)',
        'CREATE TABLE item(id INTEGER PRIMARY KEY AUTOINCREMENT, org_id INTEGER REFERENCES org(id), name TEXT, status TEXT, qty INTEGER)',
        'CREATE TABLE tag(id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE item_tag(id INTEGER PRIMARY KEY, item_id INTEGER REFERENCES item(id), tag_id INTEGER REFERENCES tag(id))',
        'CREATE INDEX item_org_status ON item(org_id,status)',
        'CREATE INDEX item_status ON item(status)',
        'CREATE INDEX item_name ON item(name COLLATE NOCASE)',
        'CREATE INDEX item_tag_item ON item_tag(item_id)',
        "INSERT INTO org VALUES(1,'Alpha'),(2,'Beta'),(3,'Gamma')",
        "INSERT INTO tag VALUES(1,'red'),(2,'blue')",
    ]
    for i in range(1, 41):
        name = ['alpha', 'Alpha_100%', 'alpha\\path', 'Beta', None][i % 5]
        steps.append(['INSERT INTO item VALUES(?,?,?,?,?)', [i, 1 + i % 3, name, ['open','closed',None][i % 3], i]])
        steps.append(['INSERT INTO item_tag VALUES(?,?,?)', [i, i, 1 + i % 2]])
    steps += [
        ['SELECT "id","name","qty" FROM "item" WHERE "id" = ?', ['7']],
        ['SELECT "id","name" FROM "item" WHERE "id" IN (?,?,?,?)', ['3','7','7','999']],
        ['SELECT COUNT(*) FROM "item" WHERE "org_id" = ? AND "status" = ?', ['2','closed']],
        ['SELECT "id","org_id","name" FROM "item" WHERE "org_id" = ? AND "status" = ? ORDER BY "id" DESC LIMIT 5 OFFSET 2', ['2','closed']],
        ['SELECT "id","name" FROM "item" WHERE ("org_id" = ? OR "status" = ?) ORDER BY "name","id" LIMIT 10 OFFSET 1', ['1','open']],
        ['SELECT "id" FROM "item" WHERE ("qty" >= ? AND "qty" <= ?) ORDER BY "id"', ['8','15']],
        ["SELECT \"id\" FROM \"item\" WHERE \"name\" LIKE ? ESCAPE '\\' ORDER BY \"id\"", ['alpha%']],
        ["SELECT \"id\" FROM \"item\" WHERE \"name\" LIKE ? ESCAPE '\\' ORDER BY \"id\"", ['%\\_100\\%%']],
        ["SELECT \"id\" FROM \"item\" WHERE \"name\" LIKE ? ESCAPE '\\' ORDER BY \"id\"", ['%\\\\path']],
        ['SELECT "id" FROM "item" WHERE NOT ("status" = ?) OR "name" IS NULL ORDER BY "id"', ['closed']],
        ['SELECT "id","name" FROM "org" WHERE "id" IN (?,?,?)', ['1','2','3']],
        ['SELECT "id","org_id" FROM "item" WHERE "org_id" IN (?,?) ORDER BY "id"', ['1','3']],
        ['SELECT "item_id","tag_id" FROM "item_tag" WHERE "item_id" IN (?,?,?) ORDER BY "id"', ['1','3','5']],
        ['SELECT "id","name" FROM "tag" WHERE "id" IN (?,?)', ['1','2']],
        ['SELECT id FROM org WHERE EXISTS (SELECT 1 FROM item i WHERE i.org_id=org.id AND i.qty>=?) ORDER BY id', ['35']],
        ['SELECT id FROM item WHERE EXISTS (SELECT 1 FROM item_tag j JOIN tag t ON j.tag_id=t.id WHERE j.item_id=item.id AND t.name=?) ORDER BY id', ['red']],
        ['INSERT INTO "item" ("org_id","name","status","qty") VALUES (?,?,?,?)', ['1','new','open','0']],
        'SELECT LAST_INSERT_ROWID()',
        ['UPDATE "item" SET "name"=? WHERE "id"=?', ['updated','41']],
        ['UPDATE "item" SET "qty"="qty"+? WHERE "id"=?', ['3','41']],
        ['SELECT id,name,qty FROM item WHERE id=?', ['41']],
        'BEGIN',
        ['UPDATE item SET qty=qty+? WHERE id=?', ['5','41']],
        ['INSERT INTO item(org_id,name) VALUES(?,?)', ['999','invalid FK']],
        'ROLLBACK',
        ['SELECT id,qty FROM item WHERE id=?', ['41']],
        ['DELETE FROM "item" WHERE "id"=?', ['41']],
        ['DELETE FROM "item" WHERE "id"=?', ['41']],
    ]
    return steps
